<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Http\Requests\Events\StoreEventRequest;
use Carbon\CarbonImmutable;

final readonly class CreateEventData
{
    public function __construct(
        public string $title,
        public string $venue,
        public CarbonImmutable $startsAt,
        public int $totalSeats,
        public int $pricePaise,
    ) {}

    public static function fromRequest(StoreEventRequest $request): self
    {
        return new self(
            title: $request->string('title')->trim()->value(),
            venue: $request->string('venue')->trim()->value(),
            startsAt: CarbonImmutable::parse($request->string('starts_at')->value())->utc(),
            totalSeats: $request->integer('total_seats'),
            pricePaise: $request->integer('price_paise'),
        );
    }
}
