<?php

declare(strict_types=1);

namespace App\Enums;

enum WebhookOutcome: string
{
    case Confirmed = 'confirmed';
    case PaymentFailed = 'payment_failed';
    case LatePaymentRefunded = 'late_payment_refunded';
    case StaleAttemptRefunded = 'stale_attempt_refunded';
    case Duplicate = 'duplicate';
    case Ignored = 'ignored';
    case AmountMismatch = 'amount_mismatch';
}
