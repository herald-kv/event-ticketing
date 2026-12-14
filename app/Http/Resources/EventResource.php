<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * @mixin Event
 */
final class EventResource extends JsonResource
{
    public const int POSTER_URL_TTL_MINUTES = 15;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'venue' => $this->venue,
            'starts_at' => $this->starts_at->toIso8601String(),
            'status' => $this->status->value,
            'total_seats' => $this->total_seats,
            'available_seats' => $this->available_seats,
            'sold_out' => $this->available_seats === 0,
            'price' => $this->price()->toArray(),
            'published_at' => $this->published_at?->toIso8601String(),
            'organiser' => $this->whenLoaded('organiser', fn (): array => [
                'id' => $this->organiser->id,
                'name' => $this->organiser->name,
            ]),
            // Generated per response and never cached, so a URL is always fresh.
            'poster_url' => $this->poster_path === null ? null : URL::temporarySignedRoute(
                'posters.show',
                now()->addMinutes(self::POSTER_URL_TTL_MINUTES),
                ['event' => $this->id],
            ),
        ];
    }
}
