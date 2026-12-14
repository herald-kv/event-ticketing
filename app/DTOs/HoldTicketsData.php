<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Http\Requests\Bookings\StoreBookingRequest;

final readonly class HoldTicketsData
{
    public function __construct(
        public int $eventId,
        public int $quantity,
        public string $idempotencyKey,
    ) {}

    public static function fromRequest(StoreBookingRequest $request): self
    {
        return new self(
            eventId: $request->integer('event_id'),
            quantity: $request->integer('quantity'),
            idempotencyKey: (string) $request->header('Idempotency-Key'),
        );
    }
}
