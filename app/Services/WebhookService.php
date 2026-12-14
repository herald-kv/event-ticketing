<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\WebhookPayload;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\WebhookOutcome;
use App\Exceptions\ApiException;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Models\ProcessedWebhook;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Processes provider webhooks exactly once.
 *
 * A webhook only ever acts on the attempt identified by its own transaction id
 * (and matching reference), never on "the booking's latest payment". So a delayed
 * webhook from an earlier, failed attempt can only change that attempt's row:
 * it never confirms the booking or touches a newer attempt.
 */
final class WebhookService
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly RefundService $refunds,
    ) {}

    public function handle(WebhookPayload $payload): WebhookOutcome
    {
        $payment = Payment::query()->where('provider_transaction_id', $payload->transactionId)->first();

        if ($payment === null || ! hash_equals($payment->idempotency_key, $payload->reference)) {
            throw ApiException::unknownTransaction();
        }

        return DB::transaction(function () use ($payload, $payment): WebhookOutcome {
            // Duplicate delivery guard. Inside the transaction, so a failed attempt
            // rolls back and a redelivery is processed again. The insert runs in a
            // savepoint (nested transaction): in PostgreSQL a failed statement aborts
            // the whole transaction otherwise.
            $record = new ProcessedWebhook;
            try {
                DB::transaction(fn () => $record->forceFill([
                    'provider_event_id' => $payload->providerEventId,
                    'payment_id' => $payment->id,
                    'outcome' => 'processing',
                    'processed_at' => now(),
                ])->save());
            } catch (UniqueConstraintViolationException) {
                return WebhookOutcome::Duplicate;
            }

            // Lock protocol: Event -> Booking -> Payment, then decide on locked copies.
            [$event, $booking] = $this->bookings->lockEventAndBooking($payment->booking_id);
            $attempt = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            $outcome = $this->apply($payload, $event, $booking, $attempt);

            $record->outcome = $outcome->value;
            $record->save();

            return $outcome;
        });
    }

    private function apply(WebhookPayload $payload, Event $event, Booking $booking, Payment $attempt): WebhookOutcome
    {
        if ($payload->amountPaise !== $attempt->amount_paise || $payload->currency !== $attempt->currency) {
            return WebhookOutcome::AmountMismatch;
        }

        if (! $payload->succeeded) {
            if ($attempt->status !== PaymentStatus::Pending) {
                return WebhookOutcome::Ignored; // out of order or already settled
            }

            $attempt->status = PaymentStatus::Failed;
            $attempt->failed_at = now()->toImmutable();
            $attempt->save();

            return WebhookOutcome::PaymentFailed; // booking stays held: the user may retry
        }

        return match ($attempt->status) {
            PaymentStatus::Pending => $this->settlePendingSuccess($event, $booking, $attempt),
            // Delayed success for an attempt we already marked failed: refund it,
            // and leave the booking and any newer attempt alone.
            PaymentStatus::Failed => $this->refund($attempt, $event, WebhookOutcome::StaleAttemptRefunded),
            PaymentStatus::Succeeded, PaymentStatus::RefundPending, PaymentStatus::Refunded => WebhookOutcome::Ignored,
        };
    }

    private function settlePendingSuccess(Event $event, Booking $booking, Payment $attempt): WebhookOutcome
    {
        if ($booking->isHoldExpired()) {
            $this->bookings->expireLocked($event, $booking); // seats go back to inventory now
        }

        if ($booking->status !== BookingStatus::Held) {
            // Late payment: the hold lapsed or was cancelled. Never confirm, never
            // re-allocate the released seats: refund instead.
            return $this->refund($attempt, $event, WebhookOutcome::LatePaymentRefunded);
        }

        $attempt->status = PaymentStatus::Succeeded;
        $attempt->paid_at = now()->toImmutable();
        $attempt->save();

        $this->bookings->confirmLocked($event, $booking);

        return WebhookOutcome::Confirmed;
    }

    private function refund(Payment $attempt, Event $event, WebhookOutcome $outcome): WebhookOutcome
    {
        $this->refunds->requestRefundLocked($attempt, $event->id);

        return $outcome;
    }
}
