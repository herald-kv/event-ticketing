<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Booking;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * IDOR protection: someone else's booking is reported as not found (404),
 * so its existence is not revealed.
 */
final class BookingPolicy
{
    public function view(User $user, Booking $booking): Response
    {
        return $this->owner($user, $booking);
    }

    public function pay(User $user, Booking $booking): Response
    {
        return $this->owner($user, $booking);
    }

    public function cancel(User $user, Booking $booking): Response
    {
        return $this->owner($user, $booking);
    }

    private function owner(User $user, Booking $booking): Response
    {
        return $booking->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
