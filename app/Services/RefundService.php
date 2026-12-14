<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Events\PaymentRefundRequested;
use App\Jobs\RefundPaymentJob;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

final class RefundService
{
    /**
     * Move a payment whose money was taken into refund_pending and queue the refund
     * (after commit). Caller must hold the payment row lock and, by protocol,
     * the event and booking locks first.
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
