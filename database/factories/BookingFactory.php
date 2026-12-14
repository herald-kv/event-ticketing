<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Note: this factory does not touch event inventory. Tests that need the
 * inventory invariant should create bookings through BookingService.
 *
 * @extends Factory<Booking>
 */
class BookingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'event_id' => Event::factory(),
            'quantity' => 1,
            'status' => BookingStatus::Held,
            'amount_paise' => 100_000,
            'currency' => 'INR',
            'hold_expires_at' => now()->addMinutes(10),
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    public function confirmed(): static
    {
        return $this->state(['status' => BookingStatus::Confirmed, 'confirmed_at' => now()]);
    }

    public function expiredHold(): static
    {
        return $this->state(['hold_expires_at' => now()->subMinute()]);
    }
}
