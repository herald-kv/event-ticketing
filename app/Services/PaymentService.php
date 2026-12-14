<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\SimulatedOutcome;
use App\Events\PaymentRefundRequested;
use App\Exceptions\ApiException;
use App\Jobs\FakePaymentProviderJob;
use App\Jobs\RefundPaymentJob;
use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PaymentService
{
    public function __construct(private readonly BookingService $bookings) {}

    /**
     * Start (or resume) payment for a held booking.
     *
     * - A pending attempt is reused with the same idempotency key, so repeated
     *   /pay calls never create a second charge.
     * - A new attempt is created only after the previous one failed.
     */
    public function initiate(Booking $booking, SimulatedOutcome $outcome = SimulatedOutcome::Success): Payment
    {
        $result = DB::transaction(function () use ($booking): Payment|ApiException {
            [$event, $locked] = $this->bookings->lockEventAndBooking($booking->id);

            if ($locked->isHoldExpired()) {
                // Commit the expiry (seats go back), then report it.
                $this->bookings->expireLocked($event, $locked);

                return ApiException::holdExpired();
            }

            if ($locked->status !== BookingStatus::Held) {
                return ApiException::bookingNotPayable();
            }

            $attempts = Payment::query()->where('booking_id', $locked->id)
                ->orderByDesc('attempt_no')->lockForUpdate()->get();

            $pending = $attempts->first(fn (Payment $p): bool => $p->status === PaymentStatus::Pending);

            if ($pending !== null) {
                return $pending;
            }

            $payment = new Payment;
            $payment->forceFill([
                'booking_id' => $locked->id,
                'attempt_no' => ($attempts->first()->attempt_no ?? 0) + 1,
                'idempotency_key' => (string) Str::uuid(),
                'amount_paise' => $locked->amount_paise,
                'currency' => $locked->currency,
                'status' => PaymentStatus::Pending,
            ])->save();

            return $payment;
        });

        if ($result instanceof ApiException) {
            throw $result;
        }

        // Unique per payment id: re-dispatching for a pending attempt is harmless.
        FakePaymentProviderJob::dispatch($result->id, $outcome);

        return $result;
    }

    /**
     * Move a payment whose money was taken into refund_pending and queue the refund.
     * Caller must hold the payment row lock (and, by protocol, the event and booking locks).
     */
    public function requestRefundLocked(Payment $payment, int $eventId): void
    {
        $payment->status->assertCanTransitionTo(PaymentStatus::RefundPending);
        $payment->status = PaymentStatus::RefundPending;
        $payment->paid_at ??= now()->toImmutable();
        $payment->save();

        PaymentRefundRequested::dispatch($payment->id, $eventId);
        DB::afterCommit(fn () => RefundPaymentJob::dispatch($payment->id));
    }
}
