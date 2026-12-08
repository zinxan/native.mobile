<?php

declare(strict_types=1);

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Native\Mobile\AsyncTask;
use Native\Mobile\Events\Screen\ScreenMounted;
use Native\Mobile\Events\Screen\ScreenResumed;
use Native\Mobile\Events\Screen\ScreenUnmounted;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use ZXN\NativeWatch\Core\Client;
use ZXN\NativeWatch\Mobile\MobileServiceProvider;

require_once __DIR__.'/Fixtures/AsyncTask.php';
require_once __DIR__.'/Fixtures/bridge.php';
require_once __DIR__.'/Fixtures/ScreenEvents.php';
require_once __DIR__.'/Fixtures/CrashReport.php';

beforeEach(function (): void {
    $this->app->useStoragePath(temporaryOutbox());
    Http::preventStrayRequests();
    Http::fake(['zxguard.test/*' => Http::response(status: 202)]);
    AsyncTask::reset(available: true);
    $GLOBALS['nativewatch_bridge'] = ['reports' => [], 'calls' => [], 'generation' => str_repeat('a', 32)];
    config([
        'nativephp-internal.running' => true,
        'nativewatch.key' => 'nw_mobile',
        'nativewatch.url' => 'https://zxguard.test',
        'nativewatch.outbox.path' => temporaryOutbox(),
    ]);
});

it('clears scope and schedules a non-blocking background flush at each native screen boundary', function (string $event): void {
    $this->app->register(MobileServiceProvider::class);
    $client = app(Client::class);
    $client->addBreadcrumb('navigation', 'Leaving this screen');
    $client->captureMessage('Before the screen boundary');

    $this->app->make(Dispatcher::class)->dispatch(new $event('App\\Screen', '/private-diary-sentinel'));

    // Screen transition never performs synchronous HTTP on the UI thread.
    Http::assertNothingSent();
    expect($client->pending())->toBe(1)
        ->and(AsyncTask::$dispatched)->toHaveCount(1);

    // Executing the background task delivers the queued report off the UI thread.
    AsyncTask::drain();
    expect($client->pending())->toBe(0);

    $client->captureMessage('After the screen boundary');
    $client->flush();

    Http::assertSent(fn (Request $request): bool => $request['message'] === 'Before the screen boundary');
    Http::assertSent(fn (Request $request): bool => $request['message'] === 'After the screen boundary'
        && $request['breadcrumbs'] === []
        && ! str_contains($request->body(), 'private-diary-sentinel'));
})->with([ScreenMounted::class, ScreenResumed::class, ScreenUnmounted::class]);

it('deduplicates background flushes across rapid tab switches and respects failure backoff', function (): void {
    Http::fake([
        'zxguard.test/*' => Http::sequence()
            ->pushFailedConnection()
            ->push(status: 202),
    ]);
    $this->app->register(MobileServiceProvider::class);
    $client = app(Client::class);
    $client->captureMessage('Slow network failure');

    $events = $this->app->make(Dispatcher::class);
    // Tab switch fires unmount + mount + resume while first async flush is still pending.
    $events->dispatch(new ScreenUnmounted('App\\TabA', '/a'));
    $events->dispatch(new ScreenMounted('App\\TabB', '/b'));
    $events->dispatch(new ScreenResumed('App\\TabB', '/b'));

    Http::assertNothingSent();
    expect(AsyncTask::$dispatched)->toHaveCount(1);

    // Background attempt fails -> enters backoff and releases pending marker.
    AsyncTask::drain();
    Http::assertSentCount(1);
    expect($client->pending())->toBe(1)
        ->and($client->isBackedOff())->toBeTrue();

    // Subsequent screen transitions during backoff schedule zero tasks and send zero HTTP requests.
    $events->dispatch(new ScreenUnmounted('App\\TabB', '/b'));
    $events->dispatch(new ScreenMounted('App\\TabC', '/c'));
    expect(AsyncTask::$dispatched)->toHaveCount(0);
    Http::assertSentCount(1);

    // Once backoff expires, the next screen transition schedules delivery cleanly.
    $this->travel(16)->seconds();
    $events->dispatch(new ScreenMounted('App\\TabD', '/d'));
    expect(AsyncTask::$dispatched)->toHaveCount(1);

    AsyncTask::drain();
    expect($client->pending())->toBe(0)
        ->and($client->isBackedOff())->toBeFalse();
    Http::assertSentCount(2);
});

it('keeps the pending dedup marker active for the full async task timeout', function (): void {
    $this->app->register(MobileServiceProvider::class);
    $client = app(Client::class);
    $client->captureMessage('Slow batch');

    $events = $this->app->make(Dispatcher::class);
    $events->dispatch(new ScreenMounted('App\\TabA', '/a'));

    expect(AsyncTask::$dispatched)->toHaveCount(1)
        ->and(AsyncTask::$dispatched[0]->timeoutSeconds)->toBe(110);

    // Still deduplicated well past 60s while the 110s task window is active.
    $this->travel(109)->seconds();
    $events->dispatch(new ScreenMounted('App\\TabB', '/b'));
    expect(AsyncTask::$dispatched)->toHaveCount(1);

    // Once the full task timeout elapses without completion, a fresh flush can be scheduled.
    $this->travel(1)->seconds();
    $events->dispatch(new ScreenMounted('App\\TabC', '/c'));
    expect(AsyncTask::$dispatched)->toHaveCount(2);
});

it('skips lifecycle scheduling when disabled by config or when AsyncTask is faked', function (bool $faked, bool $enabled): void {
    config(['nativewatch.outbox.flush_on_lifecycle' => $enabled]);
    AsyncTask::$faked = $faked;

    $this->app->register(MobileServiceProvider::class);
    $client = app(Client::class);
    $client->addBreadcrumb('navigation', 'Cleared even without flush');
    $client->captureMessage('Queued event');

    $this->app->make(Dispatcher::class)->dispatch(new ScreenMounted('App\\Screen', '/'));

    Http::assertNothingSent();
    expect(AsyncTask::$dispatched)->toHaveCount(0)
        ->and($client->pending())->toBe(1)
        ->and($client->scope->breadcrumbs->all())->toBe([]);
})->with([
    'config disabled' => [false, false],
    'AsyncTask faked' => [true, true],
]);

it('flushes queued reports after background async and scheduled commands finish', function (): void {
    config(['nativewatch.outbox.flush_on_lifecycle' => false]);
    $this->app->register(MobileServiceProvider::class);
    $client = app(Client::class);
    $client->captureMessage('Queued from UI screen');
    $client->addBreadcrumb('sync', 'Background breadcrumb');

    $events = $this->app->make(Dispatcher::class);
    $events->dispatch(new CommandFinished('native:async:run', new ArrayInput([]), new NullOutput, 0));

    expect($client->pending())->toBe(0)
        ->and($client->scope->breadcrumbs->all())->toBe([]);
    Http::assertSent(fn (Request $request): bool => $request['message'] === 'Queued from UI screen');

    // nativewatch:* commands do not double-flush via the background command listener.
    $client->captureMessage('Waiting for explicit flush');
    $events->dispatch(new CommandFinished('nativewatch:flush', new ArrayInput([]), new NullOutput, 0));
    expect($client->pending())->toBe(1);

    // Scheduled device commands via Runtime::artisan() flush when the bridge is active.
    $events->dispatch(new CommandFinished('schedule:run', new ArrayInput([]), new NullOutput, 0));
    expect($client->pending())->toBe(0);
    Http::assertSent(fn (Request $request): bool => $request['message'] === 'Waiting for explicit flush');
});

it('collects the previous native crash on screen mount without blocking and delivers it in background', function (): void {
    $entry = nativeCrashReport();
    $GLOBALS['nativewatch_bridge']['reports'] = [$entry];
    $this->app->register(MobileServiceProvider::class);
    Http::assertNothingSent();

    $this->app->make(Dispatcher::class)->dispatch(new ScreenMounted('App\\Screen', '/'));

    Http::assertNothingSent();
    expect($GLOBALS['nativewatch_bridge']['calls'])->toContain(
        ['NativeWatch.DeleteCrashReports', ['ids' => [$entry['id']]]],
    )->and(AsyncTask::$dispatched)->toHaveCount(1);

    AsyncTask::drain();

    Http::assertSent(fn (Request $request): bool => $request['event_id'] === $entry['id']
        && $request['context']['crash']['mechanism'] === 'ios.nsexception');
});

it('collects a prior PHP fatal on the first native screen without blocking or request termination', function (): void {
    $this->app->register(MobileServiceProvider::class);
    $directory = storage_path('nativewatch');
    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }
    $log = $directory.'/php-errors.log';
    $previous = is_file($log) ? file_get_contents($log) : null;
    file_put_contents($log, '[02-Nov-2026 13:00:00 UTC] PHP Fatal error:  Prior native fatal in '.base_path('app/Import.php').' on line 42'."\n");

    try {
        $this->app->make(Dispatcher::class)->dispatch(new ScreenMounted('App\\Screen', '/'));
        Http::assertNothingSent();
        expect(file_get_contents($log))->toBe('')
            ->and(AsyncTask::$dispatched)->toHaveCount(1);

        AsyncTask::drain();

        Http::assertSent(fn (Request $request): bool => $request['exception']['value'] === 'Prior native fatal'
            && $request['level'] === 'fatal');
    } finally {
        if ($previous === null) {
            unlink($log);
        } else {
            file_put_contents($log, $previous);
        }
    }
});
