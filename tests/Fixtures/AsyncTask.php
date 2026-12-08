<?php

declare(strict_types=1);

namespace Native\Mobile;

use Closure;

if (! class_exists(PendingAsyncTask::class)) {
    final class PendingAsyncTask
    {
        public int $timeoutSeconds = 60;

        public ?Closure $failedCallback = null;

        public function __construct(public readonly Closure $work) {}

        public function timeout(int $seconds): static
        {
            $this->timeoutSeconds = $seconds;

            return $this;
        }

        public function failed(Closure $callback): static
        {
            $this->failedCallback = $callback;

            return $this;
        }

        public function start(): bool
        {
            if (! AsyncTask::$available) {
                return false;
            }

            AsyncTask::$dispatched[] = $this;

            return true;
        }
    }
}

if (! class_exists(AsyncTask::class)) {
    final class AsyncTask
    {
        public static bool $available = false;

        public static bool $faked = false;

        /** @var list<PendingAsyncTask> */
        public static array $dispatched = [];

        public static function dispatch(Closure $work): PendingAsyncTask
        {
            return new PendingAsyncTask($work);
        }

        public static function isFaked(): bool
        {
            return self::$faked;
        }

        public static function drain(): int
        {
            $tasks = self::$dispatched;
            self::$dispatched = [];

            foreach ($tasks as $task) {
                ($task->work)();
            }

            return count($tasks);
        }

        public static function reset(bool $available = false): void
        {
            self::$available = $available;
            self::$faked = false;
            self::$dispatched = [];
        }
    }
}
