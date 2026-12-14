<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $provider_event_id
 * @property int|null $payment_id
 * @property string $outcome
 * @property CarbonImmutable $processed_at
 */
#[Fillable([])]
class ProcessedWebhook extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['processed_at' => 'immutable_datetime'];
    }
}
