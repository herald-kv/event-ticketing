<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bookings;

use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Services\BookingService;
use Illuminate\Support\Facades\Gate;

final class CancelBookingController extends Controller
{
    public function __construct(private readonly BookingService $bookings) {}

    public function __invoke(Booking $booking): BookingResource
    {
        Gate::authorize('cancel', $booking);

        return new BookingResource($this->bookings->cancel($booking)->load('latestPayment'));
    }
}
