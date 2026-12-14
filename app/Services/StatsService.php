<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\ValueObjects\Money;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Definitions:
 * - tickets_sold: SUM(quantity) of CONFIRMED bookings.
 * - revenue: SUM(amount) of SUCCEEDED payments. Refunded and refund-pending payments
 *   are excluded, so a cancelled confirmed booking drops out of revenue. The
 *   one-success-per-booking unique index means a booking can contribute at most once.
 * - refunded: informational, refund_pending + refunded.
 *
 * Cached in Redis and invalidated by listeners whenever a booking or payment changes.
 */
final class StatsService
{
    public const int TTL_SECONDS = 600;

    /**
     * @return array<string, mixed>
     */
    public function global(): array
    {
        return $this->remember('stats:global', fn (): array => $this->compute(null));
    }

    /**
     * @return array<string, mixed>
     */
    public function forEvent(int $eventId): array
    {
        return $this->remember("stats:event:{$eventId}", fn (): array => $this->compute($eventId));
    }

    public function forget(int $eventId): void
    {
        Cache::forget('stats:global');
        Cache::forget("stats:event:{$eventId}");
    }

    /**
     * Atomic lock around the rebuild: on a cold cache, one request computes the
     * stats while concurrent requests wait for it instead of all hitting the database.
     *
     * @param  Closure(): array<string, mixed>  $compute
     * @return array<string, mixed>
     */
    private function remember(string $key, Closure $compute): array
    {
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        return Cache::lock("{$key}:rebuild", 10)->block(5, function () use ($key, $compute): array {
            $cached = Cache::get($key);

            if (is_array($cached)) {
                return $cached;
            }

            $stats = $compute();
            Cache::put($key, $stats, self::TTL_SECONDS);

            return $stats;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function compute(?int $eventId): array
    {
        $bookings = Booking::query()->when($eventId, fn (Builder $q) => $q->where('event_id', $eventId));
        $payments = Payment::query()->when($eventId, fn (Builder $q) => $q->whereIn(
            'booking_id',
            Booking::query()->select('id')->where('event_id', $eventId),
        ));

        return [
            'event_id' => $eventId,
            'tickets_sold' => (int) (clone $bookings)->where('status', BookingStatus::Confirmed)->sum('quantity'),
            'revenue' => Money::inr((int) (clone $payments)->where('status', PaymentStatus::Succeeded)->sum('amount_paise'))->toArray(),
            'refunded' => Money::inr((int) (clone $payments)
                ->whereIn('status', [PaymentStatus::RefundPending, PaymentStatus::Refunded])->sum('amount_paise'))->toArray(),
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
