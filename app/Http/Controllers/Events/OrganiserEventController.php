<?php

declare(strict_types=1);

namespace App\Http\Controllers\Events;

use App\DTOs\CreateEventData;
use App\DTOs\UpdateEventData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\StoreEventRequest;
use App\Http\Requests\Events\UpdateEventRequest;
use App\Http\Requests\Events\UploadPosterRequest;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Models\User;
use App\Services\EventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

final class OrganiserEventController extends Controller
{
    public function __construct(private readonly EventService $events) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return EventResource::collection(
            $user->organisedEvents()->latest('id')->paginate(20),
        );
    }

    public function store(StoreEventRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $event = $this->events->create($user, CreateEventData::fromRequest($request));

        return (new EventResource($event))->response()->setStatusCode(201);
    }

    public function update(UpdateEventRequest $request, Event $event): EventResource
    {
        return new EventResource($this->events->update($event, UpdateEventData::fromRequest($request)));
    }

    public function publish(Event $event): EventResource
    {
        Gate::authorize('update', $event);

        return new EventResource($this->events->publish($event));
    }

    public function uploadPoster(UploadPosterRequest $request, Event $event): EventResource
    {
        /** @var UploadedFile $file */
        $file = $request->file('poster');

        return new EventResource($this->events->attachPoster($event, $file));
    }
}
