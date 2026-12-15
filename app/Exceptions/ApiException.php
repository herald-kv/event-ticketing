<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A domain error with a stable, machine-readable code.
 * Rendered as {"error": {"code": "...", "message": "..."}}.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['error' => ['code' => $this->errorCode, 'message' => $this->getMessage()]],
            $this->status,
            $this->headers,
        );
    }

    public static function forbidden(): self
    {
        return new self('FORBIDDEN', 'You are not allowed to perform this action.', 403);
    }

    public static function invalidCredentials(): self
    {
        return new self('INVALID_CREDENTIALS', 'These credentials do not match our records.', 401);
    }

    public static function idempotencyKeyMissing(): self
    {
        return new self('IDEMPOTENCY_KEY_MISSING', 'An Idempotency-Key header (1-100 characters: letters, digits, - _ : .) is required.', 400);
    }

    public static function idempotencyKeyReused(): self
    {
        return new self('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with a different request.', 409);
    }

    public static function requestInProgress(): self
    {
        return new self('REQUEST_IN_PROGRESS', 'A request with this Idempotency-Key is still being processed.', 409, ['Retry-After' => '1']);
    }

    public static function soldOut(): self
    {
        return new self('SOLD_OUT', 'Not enough seats are available for this event.', 409);
    }

    public static function eventNotBookable(): self
    {
        return new self('EVENT_NOT_BOOKABLE', 'This event is not open for booking.', 422);
    }

    public static function eventNotPublishable(string $reason): self
    {
        return new self('EVENT_NOT_PUBLISHABLE', $reason, 422);
    }

    public static function capacityBelowOccupied(int $occupied): self
    {
        return new self('CAPACITY_BELOW_OCCUPIED', "Capacity cannot be lower than the {$occupied} seats already held or sold.", 422);
    }

    public static function holdExpired(): self
    {
        return new self('HOLD_EXPIRED', 'The hold on this booking has expired and its seats were released.', 422);
    }

    public static function bookingNotPayable(): self
    {
        return new self('BOOKING_NOT_PAYABLE', 'Only held bookings can be paid.', 409);
    }

    public static function bookingNotCancellable(): self
    {
        return new self('BOOKING_NOT_CANCELLABLE', 'Only held or confirmed bookings can be cancelled.', 409);
    }

    public static function cancellationWindowClosed(): self
    {
        return new self('CANCELLATION_WINDOW_CLOSED', 'Paid bookings can only be cancelled up to 24 hours before the event.', 422);
    }

    public static function invalidSignature(): self
    {
        return new self('INVALID_SIGNATURE', 'The webhook signature is missing, invalid or expired.', 401);
    }

    public static function unknownTransaction(): self
    {
        return new self('UNKNOWN_TRANSACTION', 'No payment attempt matches this transaction.', 422);
    }

    public static function amountMismatch(): self
    {
        return new self('AMOUNT_MISMATCH', 'The paid amount or currency does not match the payment attempt.', 422);
    }

    public static function eventNotSoldOut(): self
    {
        return new self('EVENT_NOT_SOLD_OUT', 'The waitlist opens only when an upcoming, published event is sold out.', 409);
    }

    public static function alreadyWaitlisted(): self
    {
        return new self('ALREADY_WAITLISTED', 'You are already on the waitlist for this event.', 409);
    }

    public static function reportNotReady(): self
    {
        return new self('REPORT_NOT_READY', 'This report is not ready for download.', 409);
    }
}
