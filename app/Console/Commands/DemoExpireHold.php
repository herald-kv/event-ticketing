<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Demo\DemoToolkit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('demo:expire-hold {booking : Booking id}')]
#[Description('Demo: make a held booking\'s 10-minute hold lapse now (seats are released lazily or by the sweeper)')]
final class DemoExpireHold extends Command
{
    public function handle(DemoToolkit $toolkit): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error('Demo commands are disabled in production.');

            return self::FAILURE;
        }

        $toolkit->expireHold((int) $this->argument('booking'))
            ? $this->components->info('Hold lapsed. Paying now returns HOLD_EXPIRED; a webhook now is refunded.')
            : $this->components->warn('No held booking with that id.');

        return self::SUCCESS;
    }
}
