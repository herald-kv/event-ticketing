<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\CreateEventData;
use App\DTOs\UpdateEventData;
use App\Enums\EventStatus;
use App\Events\EventPublished;
use App\Events\EventUpdated;
use App\Exceptions\ApiException;
use App\Exceptions\InvalidStateTransition;
use App\Models\Event;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class EventService
{
    public const string POSTER_DISK = 'local';

    public function create(User $organiser, CreateEventData $data): Event
    {
        $event = new Event([
            'title' => $data->title,
            'venue' => $data->venue,
            'starts_at' => $data->startsAt,
            'price_paise' => $data->pricePaise,
        ]);
        $event->organiser()->associate($organiser);
        $event->total_seats = $data->totalSeats;
        $event->available_seats = $data->totalSeats;
        $event->status = EventStatus::Draft;
        $event->save();

        return $event;
    }

    /**
     * Capacity changes run under the event row lock, the same lock every booking
     * operation takes, so held and sold seats cannot change underneath us.
     */
    public function update(Event $event, UpdateEventData $data): Event
    {
        return DB::transaction(function () use ($event, $data): Event {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $locked->fill($data->fillableAttributes());

            if ($data->totalSeats !== null) {
                $occupied = $locked->occupiedSeats();

                if ($data->totalSeats < $occupied) {
                    throw ApiException::capacityBelowOccupied($occupied);
                }

                $locked->total_seats = $data->totalSeats;
                $locked->available_seats = $data->totalSeats - $occupied;
            }

            $locked->save();

            if ($locked->isPublished()) {
                EventUpdated::dispatch($locked->id);
            }

            return $locked;
        });
    }

    public function publish(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($locked->isPublished()) {
                throw InvalidStateTransition::between('event', 'published', 'published');
            }

            if ($locked->hasStarted()) {
                throw ApiException::eventNotPublishable('An event can only be published before it starts.');
            }

            if ($locked->total_seats < 1) {
                throw ApiException::eventNotPublishable('An event needs at least one seat.');
            }

            $locked->status = EventStatus::Published;
            $locked->published_at = now()->toImmutable();
            $locked->save();

            EventPublished::dispatch($locked->id);

            return $locked;
        });
    }

    /**
     * Stored on the private disk under a random name: the path is never exposed,
     * and the file is served only through a temporary signed URL.
     */
    public function attachPoster(Event $event, UploadedFile $file): Event
    {
        $disk = Storage::disk(self::POSTER_DISK);
        $path = $disk->putFile('posters', $file);

        if ($path === false) {
            throw new \RuntimeException('Poster could not be stored.');
        }

        $previous = $event->poster_path;
        $event->poster_path = $path;
        $event->save();

        if ($previous !== null) {
            $disk->delete($previous);
        }

        if ($event->isPublished()) {
            EventUpdated::dispatch($event->id);
        }

        return $event;
    }
}
