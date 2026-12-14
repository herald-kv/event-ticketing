<?php

declare(strict_types=1);

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Services\Demo\DemoToolkit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Local-only demo console. The page itself is a plain API client: every user
 * action goes through the public API. These endpoints only cover what a browser
 * cannot do on its own.
 */
final class DemoController extends Controller
{
    public function __construct(private readonly DemoToolkit $toolkit) {}

    public function page(): View
    {
        return view('demo', [
            'mailpitUrl' => (string) config('demo.mailpit_url'),
        ]);
    }

    /**
     * A fresh event (or an existing one) plus N attendee tokens, so the browser can
     * fire N truly parallel booking requests through the real API.
     */
    public function prepareStampede(Request $request): JsonResponse
    {
        $data = $request->validate([
            'seats' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'requests' => ['sometimes', 'integer', 'min:2', 'max:100'],
        ]);

        $event = $this->toolkit->freshStampedeEvent((int) ($data['seats'] ?? 5));
        $tokens = $this->toolkit->issueTokens($this->toolkit->stampedeAttendees((int) ($data['requests'] ?? 50)));

        return response()->json(['event' => new EventResource($event), 'tokens' => $tokens]);
    }

    /**
     * The same race, server-side: N separate PHP processes released together.
     */
    public function processStampede(Request $request): JsonResponse
    {
        $data = $request->validate([
            'seats' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'requests' => ['sometimes', 'integer', 'min:2', 'max:100'],
        ]);

        $event = $this->toolkit->freshStampedeEvent((int) ($data['seats'] ?? 5));
        $results = $this->toolkit->runProcessStampede($event, (int) ($data['requests'] ?? 50));

        return response()->json([
            'event_id' => $event->id,
            'booked' => $results->where('ok', true)->count(),
            'rejected' => $results->where('ok', false)->countBy('code'),
            'slowest_ms' => $results->max('waited_ms'),
            'inventory' => $this->toolkit->inventory($event),
        ]);
    }

    public function inventory(Event $event): JsonResponse
    {
        return response()->json($this->toolkit->inventory($event));
    }

    public function expireHold(Booking $booking): JsonResponse
    {
        return response()->json(['expired' => $this->toolkit->expireHold($booking->id)]);
    }

    public function webhook(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:deliver,replay,tamper,wrong_amount'],
            'status' => ['sometimes', 'in:succeeded,failed'],
        ]);

        try {
            /** @var 'deliver'|'replay'|'tamper'|'wrong_amount' $mode */
            $mode = $data['mode'];
            $deliveries = $this->toolkit->redeliverWebhook($payment, $mode, $data['status'] ?? 'succeeded');
        } catch (RuntimeException $e) {
            return response()->json(['error' => ['code' => 'NOT_CHARGED_YET', 'message' => $e->getMessage()]], 409);
        }

        return response()->json(['deliveries' => $deliveries]);
    }
}
