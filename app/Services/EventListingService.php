<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\EventFilters;
use App\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

/**
 * Public listing: cached, and still never stale about availability.
 *
 * - The page of events (static data plus organiser) is cached under a key made
 *   from a version number and the normalised filters. Publishing or editing an
 *   event bumps the version, which invalidates every cached page at once.
 * - Availability changes constantly (holds, expiries, cancellations), so it is
 *   never cached: it is read live with ONE query for all events on the page.
 */
final class EventListingService
{
    public const string VERSION_KEY = 'events:list:version';

    public const int TTL_SECONDS = 300;

    /**
     * @return LengthAwarePaginator<int, Event>
     */
    public function list(EventFilters $filters): LengthAwarePaginator
    {
        $key = sprintf('events:list:v%d:%s', $this->version(), $filters->cacheKey());

        /** @var array{items: list<Event>, total: int} $cached */
        $cached = Cache::remember($key, self::TTL_SECONDS, function () use ($filters): array {
            $page = $this->query($filters)->paginate(perPage: $filters->perPage, page: $filters->page);

            return ['items' => array_values($page->getCollection()->all()), 'total' => $page->total()];
        });

        // Build a fresh paginator from copies: nothing downstream can mutate what is cached.
        $page = new LengthAwarePaginator(
            array_map(static fn (Event $event): Event => clone $event, $cached['items']),
            $cached['total'],
            $filters->perPage,
            $filters->page,
        );

        $this->withLiveAvailability($page);

        return $page;
    }

    public function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }

    public function bumpVersion(): void
    {
        Cache::add(self::VERSION_KEY, 1);
        Cache::increment(self::VERSION_KEY);
    }

    /**
     * @return Builder<Event>
     */
    private function query(EventFilters $filters): Builder
    {
        return Event::query()
            ->published()
            ->upcoming()
            ->with('organiser:id,name') // eager loaded: no N+1
            ->when($filters->from, fn (Builder $q) => $q->where('starts_at', '>=', $filters->from))
            ->when($filters->to, fn (Builder $q) => $q->where('starts_at', '<=', $filters->to))
            ->when($filters->venue, fn (Builder $q) => $q->where('venue', 'like', '%'.$this->escapeLike((string) $filters->venue).'%'))
            ->when($filters->maxPricePaise !== null, fn (Builder $q) => $q->where('price_paise', '<=', $filters->maxPricePaise))
            ->when($filters->search, fn (Builder $q) => $q->where(function (Builder $inner) use ($filters): void {
                $term = '%'.$this->escapeLike((string) $filters->search).'%';
                $inner->where('title', 'like', $term)->orWhere('venue', 'like', $term);
            }))
            ->orderBy('starts_at')
            ->orderBy('id');
    }

    /**
     * One query for the whole page, whatever its size.
     *
     * @param  LengthAwarePaginator<int, Event>  $page
     */
    private function withLiveAvailability(LengthAwarePaginator $page): void
    {
        $events = $page->getCollection();

        if ($events->isEmpty()) {
            return;
        }

        $seats = Event::query()->whereKey($events->pluck('id')->all())->pluck('available_seats', 'id');

        $events->each(function (Event $event) use ($seats): void {
            $event->available_seats = (int) ($seats[$event->id] ?? 0);
            $event->syncOriginalAttribute('available_seats');
        });
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
