<?php

declare(strict_types=1);

namespace App\Http\Controllers\Events;

use App\DTOs\EventFilters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\ListEventsRequest;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Services\EventListingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class PublicEventController extends Controller
{
    public function __construct(private readonly EventListingService $listing) {}

    /**
     * Upcoming published events: filtered, paginated, cached, rate-limited.
     *
     * @unauthenticated
     */
    public function index(ListEventsRequest $request): AnonymousResourceCollection
    {
        $page = $this->listing->list(EventFilters::fromRequest($request))
            ->withPath($request->url())
            ->withQueryString();

        return EventResource::collection($page);
    }

    /**
     * Public route: a bearer token is optional and lets an organiser see their own draft.
     *
     * @unauthenticated
     */
    public function show(Request $request, Event $event): EventResource
    {
        Gate::forUser($request->user('sanctum'))->authorize('view', $event);

        return new EventResource($event->load('organiser:id,name'));
    }
}
