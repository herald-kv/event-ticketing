<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bookings;

use App\DTOs\HoldTicketsData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookings\StoreBookingRequest;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class BookingController extends Controller
{
    public function __construct(private readonly BookingService $bookings) {}

    /**
     * Always scoped to the caller: there is no way to list someone else's bookings.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return BookingResource::collection(
            $user->bookings()->with(['event.organiser:id,name', 'latestPayment'])->latest('id')->paginate(20),
        );
    }

    public function show(Booking $booking): BookingResource
    {
        Gate::authorize('view', $booking);

        return new BookingResource($booking->load(['event.organiser:id,name', 'latestPayment']));
    }

    public function store(StoreBookingRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $booking = $this->bookings->hold($user, HoldTicketsData::fromRequest($request));

        return (new BookingResource($booking))->response()->setStatusCode(201);
    }
}
