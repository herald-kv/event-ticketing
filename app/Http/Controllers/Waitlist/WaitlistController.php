<?php

declare(strict_types=1);

namespace App\Http\Controllers\Waitlist;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\User;
use App\Services\WaitlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class WaitlistController extends Controller
{
    public function __construct(private readonly WaitlistService $waitlist) {}

    public function store(Request $request, Event $event): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $entry = $this->waitlist->join($user, $event);

        return response()->json(['data' => [
            'event_id' => $event->id,
            'position' => $this->waitlist->position($entry),
            'joined_at' => $entry->created_at->toIso8601String(),
        ]], 201);
    }

    public function destroy(Request $request, Event $event): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->waitlist->leave($user, $event);

        return response()->noContent();
    }
}
