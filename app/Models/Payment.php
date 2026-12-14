<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per payment attempt. System-managed: written only by PaymentService
 * and WebhookService.
 *
 * @property int $id
 * @property int $booking_id
 * @property int $attempt_no
 * @property string $idempotency_key
 * @property string|null $provider_transaction_id
 * @property int $amount_paise
 * @property string $currency
 * @property PaymentStatus $status
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable|null $refunded_at
 */
#[Fillable([])]
#[Hidden(['idempotency_key', 'success_guard', 'pending_guard'])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['currency' => 'INR'];

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function amount(): Money
    {
        return new Money($this->amount_paise, $this->currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt_no' => 'integer',
            'amount_paise' => 'integer',
            'status' => PaymentStatus::class,
            'paid_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
        ];
    }
}
