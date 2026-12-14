<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'attempt_no' => 1,
            'idempotency_key' => (string) Str::uuid(),
            'provider_transaction_id' => null,
            'amount_paise' => 100_000,
            'currency' => 'INR',
            'status' => PaymentStatus::Pending,
        ];
    }

    public function succeeded(): static
    {
        return $this->state(fn (): array => [
            'status' => PaymentStatus::Succeeded,
            'provider_transaction_id' => 'txn_'.Str::random(24),
            'paid_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => PaymentStatus::Failed,
            'provider_transaction_id' => 'txn_'.Str::random(24),
            'failed_at' => now(),
        ]);
    }
}
