<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Http\Requests\Events\ListEventsRequest;
use Carbon\CarbonImmutable;

final readonly class EventFilters
{
    public function __construct(
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
        public ?string $venue = null,
        public ?int $maxPricePaise = null,
        public ?string $search = null,
        public int $perPage = 15,
        public int $page = 1,
    ) {}

    public static function fromRequest(ListEventsRequest $request): self
    {
        return new self(
            from: $request->filled('from') ? CarbonImmutable::parse($request->string('from')->value())->startOfDay() : null,
            to: $request->filled('to') ? CarbonImmutable::parse($request->string('to')->value())->endOfDay() : null,
            venue: $request->filled('venue') ? $request->string('venue')->trim()->value() : null,
            maxPricePaise: $request->filled('max_price_paise') ? $request->integer('max_price_paise') : null,
            search: $request->filled('q') ? $request->string('q')->trim()->value() : null,
            perPage: $request->integer('per_page', 15),
            page: max(1, $request->integer('page', 1)),
        );
    }

    /**
     * Stable cache key: the same filters always produce the same key, whatever
     * the order or formatting of the query string.
     */
    public function cacheKey(): string
    {
        return sha1(json_encode([
            'from' => $this->from?->toDateString(),
            'to' => $this->to?->toDateString(),
            'venue' => $this->venue !== null ? mb_strtolower($this->venue) : null,
            'max' => $this->maxPricePaise,
            'q' => $this->search !== null ? mb_strtolower($this->search) : null,
            'per_page' => $this->perPage,
            'page' => $this->page,
        ], JSON_THROW_ON_ERROR));
    }
}
