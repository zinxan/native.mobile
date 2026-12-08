<?php

declare(strict_types=1);

namespace ZXN\NativeWatch\Mobile;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;
use JsonException;
use Native\Mobile\AsyncTask;
use Throwable;
use ZXN\NativeWatch\Core\Client;
use ZXN\NativeWatch\Core\Config;

/**
 * Coordinates outbox flushing off the NativeUI thread.
 *
 * UI lifecycle hooks only schedule a deduplicated background AsyncTask and return immediately;
 * network delivery runs on NativePHP's background PHP pool or after background artisan commands.
 */
final readonly class BackgroundFlush
{
    private const int MIN_TASK_TIMEOUT_SECONDS = 30;

    public function __construct(
        private Client $client,
        private Config $config,
        private Repository $repository,
        private string $outboxPath,
    ) {}

    /**
     * Request an asynchronous outbox flush without blocking the UI thread.
     */
    public function schedule(): bool
    {
        if (! $this->lifecycleFlushEnabled() || ! $this->hasDeliverableWork() || ! $this->canDispatchAsyncTask()) {
            return false;
        }

        $timeout = $this->taskTimeout();

        if (! $this->acquirePendingMarker($timeout)) {
            return false;
        }

        try {
            $started = AsyncTask::dispatch(static function (): void {
                app(self::class)->run();
            })
                ->timeout($timeout)
                ->failed(static function (): void {})
                ->start();
        } catch (Throwable) {
            $this->releasePendingMarker();

            return false;
        }

        if (! $started) {
            $this->releasePendingMarker();

            return false;
        }

        return true;
    }

    /**
     * Flush queued events from a background context and clear its scope.
     */
    public function run(): int
    {
        try {
            $this->client->storeActivities();

            return $this->client->flush($this->flushLimit());
        } catch (Throwable) {
            return 0;
        } finally {
            $this->releasePendingMarker();
            $this->client->scope->clear();
        }
    }

    private function lifecycleFlushEnabled(): bool
    {
        return (bool) $this->repository->get('nativewatch.outbox.flush_on_lifecycle', true);
    }

    private function hasDeliverableWork(): bool
    {
        return $this->client->isEnabled()
            && ! $this->client->isBackedOff()
            && $this->client->pending() > 0;
    }

    private function canDispatchAsyncTask(): bool
    {
        return class_exists(AsyncTask::class) && ! AsyncTask::isFaked();
    }

    private function flushLimit(): int
    {
        return max(1, (int) $this->repository->get('nativewatch.outbox.flush_limit', 10));
    }

    private function taskTimeout(): int
    {
        return max(self::MIN_TASK_TIMEOUT_SECONDS, (int) ceil($this->config->timeout * $this->flushLimit() + 10));
    }

    private function acquirePendingMarker(int $ttlSeconds): bool
    {
        $marker = $this->pendingMarkerPath();
        $now = Carbon::now()->getTimestamp();
        $pid = getmypid() ?: 0;

        if ($this->isPendingMarkerActive($marker, $now, $pid)) {
            return false;
        }

        if (! is_dir($this->outboxPath)) {
            @mkdir($this->outboxPath, 0755, true);
        }

        try {
            $payload = json_encode(['pid' => $pid, 'until' => $now + $ttlSeconds], JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        @file_put_contents($marker, $payload, LOCK_EX);

        return true;
    }

    private function isPendingMarkerActive(string $marker, int $now, int $pid): bool
    {
        $raw = @file_get_contents($marker);

        if ($raw === false || $raw === '') {
            return false;
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        if (! is_array($decoded)) {
            return false;
        }

        $storedPid = is_int($decoded['pid'] ?? null) ? $decoded['pid'] : 0;
        $until = is_int($decoded['until'] ?? null) ? $decoded['until'] : 0;

        return $storedPid === $pid && $until > $now;
    }

    private function releasePendingMarker(): void
    {
        $marker = $this->pendingMarkerPath();

        if (is_file($marker)) {
            @unlink($marker);
        }
    }

    private function pendingMarkerPath(): string
    {
        return $this->outboxPath.'/.flush-pending';
    }
}
