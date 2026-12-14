<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public const string PASSWORD = 'password';

    public const string DOMAIN = 'event-ticketing.test';

    /**
     * Idempotent: if the demo admin already exists, nothing is created again,
     * so `make setup` can be re-run safely.
     */
    public function run(): void
    {
        if (User::query()->where('email', 'admin@'.self::DOMAIN)->exists()) {
            $this->command->info('Demo data already present: skipping.');

            return;
        }

        DB::transaction(function (): void {
            $this->user('Admin', 'admin', Role::Admin);
            $organisers = [
                $this->user('Organiser One', 'organiser1', Role::Organiser),
                $this->user('Organiser Two', 'organiser2', Role::Organiser),
            ];
            $attendees = collect(range(1, 20))
                ->map(fn (int $i): User => $this->user("Attendee {$i}", "attendee{$i}", Role::Attendee));

            foreach ($organisers as $organiser) {
                Event::factory()->count(4)->for($organiser, 'organiser')->create();
                Event::factory()->draft()->for($organiser, 'organiser')->create(['title' => 'Draft: upcoming showcase']);
            }

            Event::factory()->past()->for($organisers[0], 'organiser')->create(['title' => 'Past: Monsoon Jazz Night']);
            Event::factory()->startingIn('12 hours')->for($organisers[1], 'organiser')
                ->create(['title' => 'Tonight: Standup Special (inside 24h cancel window)']);
            Event::factory()->seats(5)->for($organisers[0], 'organiser')
                ->create(['title' => 'Stampede Demo: 5 seats only', 'price_paise' => 99_900]);
            $soldOut = Event::factory()->seats(2)->for($organisers[1], 'organiser')
                ->create(['title' => 'Sold out: Intimate Acoustic Session']);

            $events = Event::query()->published()->upcoming()
                ->where('total_seats', '>=', 50)->orderBy('id')->limit(3)->get();

            foreach ($events as $index => $event) {
                foreach ($attendees->slice($index * 4, 4) as $attendee) {
                    $this->confirmedBooking($event, $attendee, random_int(1, 3));
                }
            }

            // Sold out for real: two paid bookings, so the inventory invariant holds.
            $this->confirmedBooking($soldOut, $attendees[18], 1);
            $this->confirmedBooking($soldOut, $attendees[19], 1);
        });
    }

    private function user(string $name, string $handle, Role $role): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => "{$handle}@".self::DOMAIN,
            'password' => self::PASSWORD,
            'role' => $role,
        ]);
    }

    /**
     * A paid booking with its successful payment. Inventory is decremented so
     * the invariant holds: available + occupied = total.
     */
    private function confirmedBooking(Event $event, User $attendee, int $quantity): void
    {
        $amount = $event->price()->times($quantity);

        $booking = new Booking;
        $booking->forceFill([
            'user_id' => $attendee->id,
            'event_id' => $event->id,
            'quantity' => $quantity,
            'status' => BookingStatus::Confirmed,
            'amount_paise' => $amount->paise,
            'currency' => $amount->currency,
            'hold_expires_at' => now()->addMinutes(10),
            'idempotency_key' => (string) Str::uuid(),
            'confirmed_at' => now(),
        ])->save();

        (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'attempt_no' => 1,
            'idempotency_key' => (string) Str::uuid(),
            'provider_transaction_id' => 'txn_seed_'.Str::random(16),
            'amount_paise' => $amount->paise,
            'currency' => $amount->currency,
            'status' => PaymentStatus::Succeeded,
            'paid_at' => now(),
        ])->save();

        $event->available_seats -= $quantity;
        $event->save();
    }
}
