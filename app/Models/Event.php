<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EventStatus;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Inventory fields (`total_seats`, `available_seats`), `status` and
 * `organiser_id` are not fillable: only EventService changes them, under a row lock.
 *
 * @property int $id
 * @property int $organiser_id
 * @property string $title
 * @property string $venue
 * @property CarbonImmutable $starts_at
 * @property int $total_seats
 * @property int $available_seats
 * @property int $price_paise
 * @property string $currency
 * @property EventStatus $status
 * @property string|null $poster_path
 * @property CarbonImmutable|null $published_at
 */
#[Fillable(['title', 'venue', 'starts_at', 'price_paise'])]
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['currency' => 'INR'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function organiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organiser_id');
    }

    /**
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * @return HasMany<WaitlistEntry, $this>
     */
    public function waitlistEntries(): HasMany
    {
        return $this->hasMany(WaitlistEntry::class);
    }

    public function price(): Money
    {
        return new Money($this->price_paise, $this->currency);
    }

    public function isPublished(): bool
    {
        return $this->status === EventStatus::Published;
    }

    public function hasStarted(): bool
    {
        return $this->starts_at->lessThanOrEqualTo(now());
    }

    public function isBookable(): bool
    {
        return $this->isPublished() && ! $this->hasStarted();
    }

    /**
     * Seats taken by held or confirmed bookings.
     */
    public function occupiedSeats(): int
    {
        return $this->total_seats - $this->available_seats;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->organiser_id === $user->id;
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function published(Builder $query): void
    {
        $query->where('status', EventStatus::Published);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function upcoming(Builder $query): void
    {
        $query->where('starts_at', '>', now());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'total_seats' => 'integer',
            'available_seats' => 'integer',
            'price_paise' => 'integer',
            'status' => EventStatus::class,
        ];
    }
}
