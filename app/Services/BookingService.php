<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\HoldTicketsData;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Events\BookingCancelled;
use App\Events\BookingConfirmed;
use App\Events\BookingExpired;
use App\Exceptions\ApiException;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Owns every booking state change and every inventory change caused by one.
 *
 * Locking protocol, used by every caller: Event row -> Booking row -> Payment row.
 * The event row is the serialisation point for all inventory changes of an event,
 * and a fixed order means two operations can never deadlock on each other.
 * Rows are always re-read after the lock is taken, and decisions are made only
 * on the locked copies.
 */
final class BookingService
{
    public const int HOLD_MINUTES = 10;

    public const int MAX_QUANTITY = 10;

    public const int CANCELLATION_CUTOFF_HOURS = 24;

    public function __construct(private readonly RefundService $refunds) {}

    /**
     * Reserve seats for 10 minutes. Safe to retry with the same Idempotency-Key:
     * it returns the original booking and never reserves twice.
     */
    public function hold(User $user, HoldTicketsData $data): Booking
    {
        $existing = $this->findByIdempotencyKey($user, $data->idempotencyKey);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($user, $data): Booking {
                $event = Event::query()->whereKey($data->eventId)->lockForUpdate()->first()
                    ?? throw (new ModelNotFoundException)->setModel(Event::class, [$data->eventId]);

                if (! $event->isBookable()) {
                    throw ApiException::eventNotBookable();
                }

                // Lazy expiry: release lapsed holds now instead of waiting for the sweeper,
                // so availability is correct even if the scheduler is down.
                $this->expireLapsedHolds($event);

                if ($event->available_seats < $data->quantity) {
                    throw ApiException::soldOut();
                }

                $event->available_seats -= $data->quantity;
                $event->save();

                $amount = $event->price()->times($data->quantity);
                $booking = new Booking;
                $booking->forceFill([
                    'user_id' => $user->id,
                    'event_id' => $event->id,
                    'quantity' => $data->quantity,
                    'status' => BookingStatus::Held,
                    'amount_paise' => $amount->paise, // price locked in now
                    'currency' => $amount->currency,
                    'hold_expires_at' => now()->addMinutes(self::HOLD_MINUTES),
                    'idempotency_key' => $data->idempotencyKey,
                ])->save();

                return $booking;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request with the same key won the race. Its transaction
            // committed and ours rolled back, so seats were reserved exactly once.
            return $this->findByIdempotencyKey($user, $data->idempotencyKey)
                ?? throw new \LogicException('Idempotent booking vanished after a unique violation.');
        }
    }

    /**
     * Cancel a booking. An unpaid hold can be released at any time; a confirmed (paid)
     * booking only up to 24 hours before the event. Seats go back to inventory and a
     * successful payment is refunded.
     */
    public function cancel(Booking $booking): Booking
    {
        $result = DB::transaction(function () use ($booking): Booking|ApiException {
            [$event, $locked] = $this->lockEventAndBooking($booking->id);

            if ($locked->isHoldExpired()) {
                $this->expireLocked($event, $locked); // commit the expiry, then report it

                return ApiException::holdExpired();
            }

            if (! $locked->status->occupiesSeats()) {
                return ApiException::bookingNotCancellable(); // already cancelled or expired
            }

            // The 24-hour cutoff is a refund policy, so it applies to paid (confirmed)
            // bookings only. An unpaid hold can always be released: no money has moved,
            // and it only returns seats sooner than the 10-minute expiry would. A payment
            // still in flight for it is refunded when it lands (late_payment_refunded).
            // Paid: allowed while now <= starts_at - 24h (exactly 24 hours before is still
            // allowed), compared at second precision because timestamps store whole seconds.
            if ($locked->status === BookingStatus::Confirmed
                && now()->startOfSecond()->greaterThan($event->starts_at->subHours(self::CANCELLATION_CUTOFF_HOURS))) {
                return ApiException::cancellationWindowClosed();
            }

            $this->cancelLocked($event, $locked);

            // Lock order continues: Event -> Booking -> Payment.
            $paid = Payment::query()->where('booking_id', $locked->id)
                ->where('status', PaymentStatus::Succeeded)->lockForUpdate()->first();

            if ($paid !== null) {
                $this->refunds->requestRefundLocked($paid, $event->id);
            }

            return $locked;
        });

        if ($result instanceof ApiException) {
            throw $result;
        }

        return $result;
    }

    /**
     * Lock an existing booking together with its event, in protocol order.
     * Must be called inside a transaction.
     *
     * @return array{Event, Booking}
     */
    public function lockEventAndBooking(int $bookingId): array
    {
        $eventId = Booking::query()->whereKey($bookingId)->value('event_id')
            ?? throw (new ModelNotFoundException)->setModel(Booking::class, [$bookingId]);

        $event = Event::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();
        $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();

        return [$event, $booking];
    }

    /**
     * Expire one lapsed hold, if it is still lapsed once locked. Used by the sweeper.
     */
    public function expire(int $bookingId): bool
    {
        return DB::transaction(function () use ($bookingId): bool {
            [$event, $booking] = $this->lockEventAndBooking($bookingId);

            if (! $booking->isHoldExpired()) {
                return false; // paid, cancelled or already expired in the meantime
            }

            $this->expireLocked($event, $booking);

            return true;
        });
    }

    /**
     * Caller must hold the locks on $event and $booking.
     */
    public function expireLocked(Event $event, Booking $booking): void
    {
        $this->releaseSeats($event, $booking, BookingStatus::Expired);
        $booking->expired_at = now()->toImmutable();
        $booking->save();

        BookingExpired::dispatch($booking->id, $event->id, $booking->user_id, $booking->quantity);
    }

    /**
     * Caller must hold the locks on $event and $booking.
     */
    public function confirmLocked(Event $event, Booking $booking): void
    {
        $booking->status->assertCanTransitionTo(BookingStatus::Confirmed);
        $booking->status = BookingStatus::Confirmed;
        $booking->confirmed_at = now()->toImmutable();
        $booking->save();

        BookingConfirmed::dispatch($booking->id, $event->id, $booking->user_id, $booking->quantity);
    }

    /**
     * Caller must hold the locks on $event and $booking.
     */
    public function cancelLocked(Event $event, Booking $booking): void
    {
        $this->releaseSeats($event, $booking, BookingStatus::Cancelled);
        $booking->cancelled_at = now()->toImmutable();
        $booking->save();

        BookingCancelled::dispatch($booking->id, $event->id, $booking->user_id, $booking->quantity);
    }

    /**
     * The only place seats are returned to inventory. It runs only on a
     * transition out of an occupying state, which is re-checked under the
     * lock, so seats are restored exactly once.
     */
    private function releaseSeats(Event $event, Booking $booking, BookingStatus $to): void
    {
        $booking->status->assertCanTransitionTo($to);

        if ($booking->status->occupiesSeats()) {
            $event->available_seats += $booking->quantity;
            $event->save();
        }

        $booking->status = $to;
    }

    /**
     * Caller must hold the event lock.
     */
    private function expireLapsedHolds(Event $event): void
    {
        Booking::query()
            ->where('event_id', $event->id)
            ->where('status', BookingStatus::Held)
            ->where('hold_expires_at', '<=', now())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(fn (Booking $booking) => $this->expireLocked($event, $booking));
    }

    private function findByIdempotencyKey(User $user, string $key): ?Booking
    {
        return $user->bookings()->where('idempotency_key', $key)->first();
    }
}
