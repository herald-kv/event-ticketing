<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BookingStatus;
use App\Models\Booking;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('demo:expire-hold {booking : Booking id}')]
#[Description('Demo: make a held booking\'s 10-minute hold lapse now (seats are released lazily or by the sweeper)')]
final class DemoExpireHold extends Command
{
    public function handle(): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error('Demo commands are disabled in production.');

            return self::FAILURE;
        }

        $updated = Booking::query()
            ->whereKey((int) $this->argument('booking'))
            ->where('status', BookingStatus::Held)
            ->update(['hold_expires_at' => now()->subSecond()]);

        $updated === 1
            ? $this->components->info('Hold lapsed. Paying now returns HOLD_EXPIRED; a webhook now is refunded.')
            : $this->components->warn('No held booking with that id.');

        return self::SUCCESS;
    }
}
