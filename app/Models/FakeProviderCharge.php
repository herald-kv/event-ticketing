<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Simulation only: the fake provider's own ledger of charges.
 *
 * @property int $id
 * @property string $idempotency_key
 * @property string $transaction_id
 * @property int $amount_paise
 * @property string $currency
 * @property string $outcome
 */
#[Fillable([])]
class FakeProviderCharge extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount_paise' => 'integer'];
    }
}
