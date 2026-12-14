<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $scope
 * @property string $key
 * @property string $request_hash
 * @property string $status
 * @property string $owner_token
 * @property CarbonImmutable $locked_until
 * @property int|null $response_status
 * @property string|null $response_body
 * @property CarbonImmutable $expires_at
 */
#[Fillable([])]
class IdempotencyRecord extends Model
{
    public const string PROCESSING = 'processing';

    public const string COMPLETED = 'completed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'locked_until' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'response_status' => 'integer',
        ];
    }
}
