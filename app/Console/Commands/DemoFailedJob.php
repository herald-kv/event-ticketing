<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DemoFlakyJob;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('demo:failed-job {--recover : End the simulated outage so queue:retry succeeds}')]
#[Description('Demo: queue a job that fails (retries + backoff -> failed_jobs), then recover and retry it')]
final class DemoFailedJob extends Command
{
    public function handle(): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error('Demo commands are disabled in production.');

            return self::FAILURE;
        }

        if ($this->option('recover')) {
            Cache::forget(DemoFlakyJob::OUTAGE_FLAG);
            $this->components->info('Outage over. Now run: php artisan queue:retry all');

            return self::SUCCESS;
        }

        Cache::forever(DemoFlakyJob::OUTAGE_FLAG, true);
        DemoFlakyJob::dispatch();
        $this->components->info('Queued a job during a simulated outage. Let the worker run, then: php artisan queue:failed');

        return self::SUCCESS;
    }
}
