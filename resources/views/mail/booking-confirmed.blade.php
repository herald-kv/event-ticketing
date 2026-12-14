Hi {{ $booking->user->name }},

Your booking is confirmed.

Event:    {{ $booking->event->title }}
Venue:    {{ $booking->event->venue }}
When:     {{ $booking->event->starts_at->format('D j M Y, H:i') }} UTC
Tickets:  {{ $booking->quantity }}
Paid:     {{ $booking->amount()->formatted }}
Booking:  #{{ $booking->id }}

You can cancel up to 24 hours before the event starts.

See you there!
