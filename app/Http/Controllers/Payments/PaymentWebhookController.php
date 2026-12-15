<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payments;

use App\DTOs\WebhookPayload;
use App\Enums\WebhookOutcome;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\PaymentWebhookRequest;
use App\Services\WebhookService;
use Illuminate\Http\JsonResponse;

final class PaymentWebhookController extends Controller
{
    public function __construct(private readonly WebhookService $webhooks) {}

    /**
     * Payment provider callback, authenticated by the HMAC signature header instead of a token.
     *
     * @unauthenticated
     */
    public function __invoke(PaymentWebhookRequest $request): JsonResponse
    {
        $outcome = $this->webhooks->handle(WebhookPayload::fromRequest($request));

        // The mismatch was recorded (committed) before we reject the delivery.
        if ($outcome === WebhookOutcome::AmountMismatch) {
            throw ApiException::amountMismatch();
        }

        return response()->json(['received' => true, 'outcome' => $outcome->value]);
    }
}
