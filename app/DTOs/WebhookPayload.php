<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Http\Requests\Payments\PaymentWebhookRequest;

final readonly class WebhookPayload
{
    public function __construct(
        public string $providerEventId,
        public string $transactionId,
        public string $reference,
        public int $amountPaise,
        public string $currency,
        public bool $succeeded,
    ) {}

    public static function fromRequest(PaymentWebhookRequest $request): self
    {
        return new self(
            providerEventId: $request->string('id')->value(),
            transactionId: $request->string('transaction_id')->value(),
            reference: $request->string('reference')->value(),
            amountPaise: $request->integer('amount_paise'),
            currency: $request->string('currency')->value(),
            succeeded: $request->string('status')->value() === 'succeeded',
        );
    }
}
