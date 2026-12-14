<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SimulatedOutcome;
use App\Models\FakeProviderCharge;
use App\Models\Payment;
use App\Support\WebhookSignature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Stands in for a real payment provider. Like a real one, it deduplicates
 * charges by the idempotency key we send: retrying a charge returns the
 * original transaction and never charges again.
 */
final class FakePaymentProvider
{
    public function charge(Payment $payment, SimulatedOutcome $outcome): FakeProviderCharge
    {
        $existing = FakeProviderCharge::query()->where('idempotency_key', $payment->idempotency_key)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            $charge = new FakeProviderCharge;
            DB::transaction(fn () => $charge->forceFill([
                'idempotency_key' => $payment->idempotency_key,
                'transaction_id' => 'txn_'.Str::lower(Str::random(24)),
                'amount_paise' => $outcome === SimulatedOutcome::WrongAmount
                    ? $payment->amount_paise + 100
                    : $payment->amount_paise,
                'currency' => $payment->currency,
                'outcome' => $outcome === SimulatedOutcome::Fail ? 'failed' : 'succeeded',
            ])->save()); // savepoint: a duplicate must not abort an outer transaction

            return $charge;
        } catch (UniqueConstraintViolationException) {
            return FakeProviderCharge::query()->where('idempotency_key', $payment->idempotency_key)->firstOrFail();
        }
    }

    /**
     * @return array{id: string, transaction_id: string, reference: string, amount_paise: int, currency: string, status: string}
     */
    public function webhookPayload(FakeProviderCharge $charge, ?string $status = null): array
    {
        $status ??= $charge->outcome;

        return [
            // Deterministic per transaction and status, so redeliveries share an id.
            'id' => "evt_{$charge->transaction_id}_{$status}",
            'transaction_id' => $charge->transaction_id,
            'reference' => $charge->idempotency_key,
            'amount_paise' => $charge->amount_paise,
            'currency' => $charge->currency,
            'status' => $status,
        ];
    }

    /**
     * POST a signed webhook. Throws on a non-2xx response so the job retries.
     *
     * @param  array<string, mixed>  $payload
     */
    public function deliver(array $payload, ?string $rawBodyOverride = null): Response
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = WebhookSignature::fromConfig()->sign($body, now()->getTimestamp());

        return Http::timeout(10)
            ->withHeaders([WebhookSignature::HEADER => $signature, 'Accept' => 'application/json'])
            ->withBody($rawBodyOverride ?? $body, 'application/json')
            ->post((string) config('services.payments.webhook_url'));
    }
}
