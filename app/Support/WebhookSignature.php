<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Stripe-style webhook signatures: `X-Signature: t=<unix>,v1=<hex hmac>`.
 * The timestamp is part of the signed message, so a captured request cannot
 * be replayed once it falls outside the tolerance window.
 */
final readonly class WebhookSignature
{
    public const string HEADER = 'X-Signature';

    public function __construct(
        private string $secret,
        private int $toleranceSeconds,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (string) config('services.payments.webhook_secret'),
            (int) config('services.payments.webhook_tolerance_seconds'),
        );
    }

    public function sign(string $rawBody, int $timestamp): string
    {
        return "t={$timestamp},v1=".$this->hmac($rawBody, $timestamp);
    }

    public function verify(?string $header, string $rawBody, int $now): bool
    {
        if ($header === null || $this->secret === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$name] = $value;
        }

        $timestamp = filter_var($parts['t'] ?? null, FILTER_VALIDATE_INT);
        $signature = $parts['v1'] ?? '';

        if ($timestamp === false || $signature === '' || abs($now - $timestamp) > $this->toleranceSeconds) {
            return false;
        }

        // Constant-time comparison: no timing side channel on the signature.
        return hash_equals($this->hmac($rawBody, $timestamp), $signature);
    }

    private function hmac(string $rawBody, int $timestamp): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$rawBody}", $this->secret);
    }
}
