<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BookingStatus;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Database\Factories\BookingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Every column is system-managed and written only by BookingService.
 *
 * @property int $id
 * @property int $user_id
 * @property int $event_id
 * @property int $quantity
 * @property BookingStatus $status
 * @property int $amount_paise
 * @property string $currency
 * @property CarbonImmutable|null $hold_expires_at
 * @property string|null $idempotency_key
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $expired_at
 * @property CarbonImmutable $created_at
 */
#[Fillable([])]
class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['currency' => 'INR'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasOne<Payment, $this>
     */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany('attempt_no');
    }

    public function amount(): Money
    {
        return new Money($this->amount_paise, $this->currency);
    }

    /**
     * The single definition of "expired" used everywhere: a held booking whose
     * hold time has been reached, whether or not the sweeper has run yet.
     */
    public function isHoldExpired(): bool
    {
        return $this->status === BookingStatus::Held
            && $this->hold_expires_at !== null
            && $this->hold_expires_at->lessThanOrEqualTo(now());
    }

    /**
     * The status a client should see: a lapsed hold reads as expired even
     * before the sweeper has released it.
     */
    public function effectiveStatus(): BookingStatus
    {
        return $this->isHoldExpired() ? BookingStatus::Expired : $this->status;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'amount_paise' => 'integer',
            'status' => BookingStatus::class,
            'hold_expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'expired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
