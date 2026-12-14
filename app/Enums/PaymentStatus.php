<?php

declare(strict_types=1);

namespace App\Enums;

use App\Exceptions\InvalidStateTransition;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case RefundPending = 'refund_pending';
    case Refunded = 'refunded';

    public function canTransitionTo(self $to): bool
    {
        return match ($this) {
            self::Pending => in_array($to, [self::Succeeded, self::Failed, self::RefundPending], true),
            // Cancelling a confirmed booking refunds its successful payment.
            self::Succeeded => $to === self::RefundPending,
            // A delayed success for an attempt we already marked failed: the money was
            // taken, so it must be refunded. It never confirms the booking.
            self::Failed => $to === self::RefundPending,
            self::RefundPending => $to === self::Refunded,
            self::Refunded => false,
        };
    }

    /**
     * @throws InvalidStateTransition
     */
    public function assertCanTransitionTo(self $to): void
    {
        if (! $this->canTransitionTo($to)) {
            throw InvalidStateTransition::between('payment', $this->value, $to->value);
        }
    }

    /**
     * Money has moved for this attempt (and may need refunding).
     */
    public function isSettled(): bool
    {
        return match ($this) {
            self::Succeeded, self::RefundPending, self::Refunded => true,
            self::Pending, self::Failed => false,
        };
    }
}
