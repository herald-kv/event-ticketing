<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Simulates the provider refund: refund_pending -> refunded, exactly once.
 * Locks only the payment row, so it cannot deadlock with the
 * Event -> Booking -> Payment protocol.
 */
final class RefundPaymentJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $paymentId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function uniqueId(): string
    {
        return (string) $this->paymentId;
    }

    public function handle(): void
    {
        DB::transaction(function (): void {
            $payment = Payment::query()->whereKey($this->paymentId)->lockForUpdate()->first();

            if ($payment === null || $payment->status !== PaymentStatus::RefundPending) {
                return;
            }

            $payment->status = PaymentStatus::Refunded;
            $payment->refunded_at = now()->toImmutable();
            $payment->save();
        });
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Refund failed permanently.', [
            'payment_id' => $this->paymentId,
            'exception' => $exception !== null ? $exception::class : null,
        ]);
    }
}
