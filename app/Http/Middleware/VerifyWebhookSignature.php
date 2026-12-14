<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\WebhookSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies the HMAC over the raw request body before anything parses it.
 */
final class VerifyWebhookSignature
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $valid = WebhookSignature::fromConfig()->verify(
            $request->header(WebhookSignature::HEADER),
            $request->getContent(),
            now()->getTimestamp(),
        );

        if (! $valid) {
            // Never log the signature or the body.
            Log::warning('Rejected webhook with an invalid signature.', ['ip' => $request->ip()]);

            throw ApiException::invalidSignature();
        }

        return $next($request);
    }
}
