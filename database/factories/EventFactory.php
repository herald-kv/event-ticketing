<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $seats = fake()->numberBetween(50, 300);

        return [
            'organiser_id' => User::factory()->organiser(),
            'title' => fake()->randomElement([
                'Indie Rock Night', 'Carnatic Classical Evening', 'Standup Comedy Gala', 'Laravel Meetup',
                'Sufi Music Festival', 'Jazz by the Bay', 'Product Design Workshop', 'Electronic Sunset Sessions',
                'Bollywood Retro Night', 'Startup Pitch Day', 'Theatre: The Last Act', 'Kids Science Fair',
            ]),
            'venue' => fake()->randomElement(['NCPA Mumbai', 'Bangalore Palace', 'Siri Fort Auditorium', 'Jio World Garden', 'Phoenix Arena']),
            'starts_at' => now()->addDays(fake()->numberBetween(7, 90))->setTime(19, 0),
            'total_seats' => $seats,
            'available_seats' => $seats,
            'price_paise' => fake()->numberBetween(5, 50) * 10_000,
            'currency' => 'INR',
            'status' => EventStatus::Published,
            'published_at' => now(),
        ];
    }

    public function draft(): static
    {
        return $this->state(['status' => EventStatus::Draft, 'published_at' => null]);
    }

    public function seats(int $total, ?int $available = null): static
    {
        return $this->state(['total_seats' => $total, 'available_seats' => $available ?? $total]);
    }

    public function soldOut(): static
    {
        return $this->state(fn (array $attributes): array => ['available_seats' => 0]);
    }

    public function startingIn(\DateInterval|string $interval): static
    {
        return $this->state(['starts_at' => now()->add($interval)]);
    }

    public function past(): static
    {
        return $this->state(['starts_at' => now()->subDays(3)]);
    }
}
