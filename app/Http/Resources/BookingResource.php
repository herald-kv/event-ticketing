<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Booking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Booking
 */
final class BookingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'quantity' => $this->quantity,
            // A lapsed hold reads as expired even before the sweeper releases it.
            'status' => $this->effectiveStatus()->value,
            'amount' => $this->amount()->toArray(),
            'hold_expires_at' => $this->hold_expires_at?->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'event' => new EventResource($this->whenLoaded('event')),
            'payment' => new PaymentResource($this->whenLoaded('latestPayment')),
        ];
    }
}
