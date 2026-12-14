<?php

declare(strict_types=1);

use App\Enums\PaymentStatus;

it('allows only the defined payment transitions', function (PaymentStatus $from, PaymentStatus $to, bool $allowed): void {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    'pending -> succeeded' => [PaymentStatus::Pending, PaymentStatus::Succeeded, true],
    'pending -> failed' => [PaymentStatus::Pending, PaymentStatus::Failed, true],
    'pending -> refund_pending (late success)' => [PaymentStatus::Pending, PaymentStatus::RefundPending, true],
    'succeeded -> refund_pending (cancel)' => [PaymentStatus::Succeeded, PaymentStatus::RefundPending, true],
    'failed -> refund_pending (stale success)' => [PaymentStatus::Failed, PaymentStatus::RefundPending, true],
    'refund_pending -> refunded' => [PaymentStatus::RefundPending, PaymentStatus::Refunded, true],
    'succeeded -> failed' => [PaymentStatus::Succeeded, PaymentStatus::Failed, false],
    'failed -> succeeded' => [PaymentStatus::Failed, PaymentStatus::Succeeded, false],
    'refunded -> succeeded' => [PaymentStatus::Refunded, PaymentStatus::Succeeded, false],
]);
