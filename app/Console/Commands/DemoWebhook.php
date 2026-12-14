<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\FakeProviderCharge;
use App\Models\Payment;
use App\Services\FakePaymentProvider;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('demo:webhook {payment : Payment attempt id}
    {--status=succeeded : succeeded|failed}
    {--replay : Deliver the same signed webhook twice}
    {--tamper : Change the body after signing}
    {--wrong-amount : Report a different amount (validly signed)}')]
#[Description('Demo: (re)deliver a signed provider webhook for a payment attempt')]
final class DemoWebhook extends Command
{
    public function handle(FakePaymentProvider $provider): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error('Demo commands are disabled in production.');

            return self::FAILURE;
        }

        $payment = Payment::query()->findOrFail((int) $this->argument('payment'));
        $charge = FakeProviderCharge::query()->where('idempotency_key', $payment->idempotency_key)->first();

        if ($charge === null) {
            $this->components->error('The provider has not charged this attempt yet. Run the queue worker first.');

            return self::FAILURE;
        }

        $payload = $provider->webhookPayload($charge, (string) $this->option('status'));

        if ($this->option('wrong-amount')) {
            $payload['amount_paise'] += 100;
            $payload['id'] .= '_wrong_amount';
        }

        $tampered = $this->option('tamper')
            ? json_encode([...$payload, 'amount_paise' => 1], JSON_THROW_ON_ERROR)
            : null;

        $deliveries = $this->option('replay') ? 2 : 1;

        foreach (range(1, $deliveries) as $n) {
            $response = $provider->deliver($payload, $tampered);
            $this->line(sprintf('Delivery %d -> HTTP %d %s', $n, $response->status(), $response->body()));
        }

        return self::SUCCESS;
    }
}
