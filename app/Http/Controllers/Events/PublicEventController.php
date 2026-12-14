<?php

declare(strict_types=1);

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class PublicEventController extends Controller
{
    /**
     * Public route: a bearer token is optional and lets an organiser see their own draft.
     */
    public function show(Request $request, Event $event): EventResource
    {
        Gate::forUser($request->user('sanctum'))->authorize('view', $event);

        return new EventResource($event->load('organiser:id,name'));
    }
}
