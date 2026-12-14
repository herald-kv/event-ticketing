<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\BookingConfirmed;
use App\Mail\BookingConfirmedMail;
use App\Models\Booking;
use Illuminate\Support\Facades\Mail;

final class SendBookingConfirmation
{
    public function handle(BookingConfirmed $event): void
    {
        $booking = Booking::query()->with(['event', 'user'])->find($event->bookingId);

        if ($booking !== null) {
            Mail::to($booking->user)->queue(new BookingConfirmedMail($booking));
        }
    }
}
