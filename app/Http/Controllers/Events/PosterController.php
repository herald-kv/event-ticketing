<?php

declare(strict_types=1);

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\EventService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PosterController extends Controller
{
    /**
     * Reached only through a temporary signed URL (the `signed` middleware
     * verifies the signature and expiry). The storage path is never exposed.
     *
     * @unauthenticated
     */
    public function show(Event $event): StreamedResponse
    {
        abort_if($event->poster_path === null, 404);

        return Storage::disk(EventService::POSTER_DISK)->response($event->poster_path, null, [
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
