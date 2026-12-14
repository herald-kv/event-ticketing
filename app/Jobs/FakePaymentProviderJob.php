<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Enums\SimulatedOutcome;
use App\Models\Payment;
use App\Services\FakePaymentProvider;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Simulates the provider processing a charge and calling our webhook.
 * Safe to retry: the provider deduplicates by the attempt's idempotency key,
 * and the webhook carries a deterministic event id.
 */
final class FakePaymentProviderJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $paymentId,
        public readonly SimulatedOutcome $outcome = SimulatedOutcome::Success,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function uniqueId(): string
    {
        return (string) $this->paymentId;
    }

    public function handle(FakePaymentProvider $provider): void
    {
        $payment = Payment::query()->find($this->paymentId);

        if ($payment === null || $payment->status !== PaymentStatus::Pending) {
            return; // already settled: nothing to charge
        }

        $charge = $provider->charge($payment, $this->outcome);

        // Record the provider's transaction id before the webhook can arrive.
        Payment::query()->whereKey($payment->id)->whereNull('provider_transaction_id')
            ->update(['provider_transaction_id' => $charge->transaction_id]);

        $provider->deliver($provider->webhookPayload($charge))->throw();
    }

    public function failed(?Throwable $exception): void
    {
        // IDs only: never the payload or signature.
        Log::error('Payment provider simulation failed permanently.', [
            'payment_id' => $this->paymentId,
            'exception' => $exception !== null ? $exception::class : null,
        ]);
    }
}
