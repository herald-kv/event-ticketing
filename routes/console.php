<?php

declare(strict_types=1);

use App\Jobs\ReleaseExpiredHolds;
use Illuminate\Support\Facades\Schedule;

// Recovery sweep for lapsed 10-minute holds (the booking flow also expires them lazily).
Schedule::job(new ReleaseExpiredHolds)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->name('release-expired-holds');

Schedule::command('idempotency:prune')->daily()->onOneServer();
