<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Demo only: fails while the "outage" flag is set, so retries, backoff, the
 * failed_jobs table and `queue:retry` can be shown live.
 */
final class DemoFlakyJob implements ShouldQueue
{
    use Queueable;

    public const string OUTAGE_FLAG = 'demo:downstream-outage';

    public int $tries = 2;

    public int $backoff = 1;

    public function handle(): void
    {
        if (Cache::get(self::OUTAGE_FLAG) === true) {
            throw new RuntimeException('Simulated downstream outage.');
        }

        Log::info('Demo flaky job succeeded.');
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Demo flaky job exhausted its retries.', ['exception' => $exception !== null ? $exception::class : null]);
    }
}
