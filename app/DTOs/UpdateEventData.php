<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Http\Requests\Events\UpdateEventRequest;
use Carbon\CarbonImmutable;

/**
 * A partial update: null means "not provided", since none of these columns is nullable.
 */
final readonly class UpdateEventData
{
    public function __construct(
        public ?string $title = null,
        public ?string $venue = null,
        public ?CarbonImmutable $startsAt = null,
        public ?int $totalSeats = null,
        public ?int $pricePaise = null,
    ) {}

    public static function fromRequest(UpdateEventRequest $request): self
    {
        return new self(
            title: $request->filled('title') ? $request->string('title')->trim()->value() : null,
            venue: $request->filled('venue') ? $request->string('venue')->trim()->value() : null,
            startsAt: $request->filled('starts_at') ? CarbonImmutable::parse($request->string('starts_at')->value())->utc() : null,
            totalSeats: $request->filled('total_seats') ? $request->integer('total_seats') : null,
            pricePaise: $request->filled('price_paise') ? $request->integer('price_paise') : null,
        );
    }

    /**
     * The mass-assignable fields that were provided. Capacity is handled separately, under a lock.
     *
     * @return array<string, string|int|CarbonImmutable>
     */
    public function fillableAttributes(): array
    {
        return array_filter([
            'title' => $this->title,
            'venue' => $this->venue,
            'starts_at' => $this->startsAt,
            'price_paise' => $this->pricePaise,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
