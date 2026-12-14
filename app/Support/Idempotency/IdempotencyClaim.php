<?php

declare(strict_types=1);

namespace App\Support\Idempotency;

use App\Models\IdempotencyRecord;

final readonly class IdempotencyClaim
{
    public function __construct(
        public IdempotencyDecision $decision,
        public ?IdempotencyRecord $record = null,
        public ?string $ownerToken = null,
    ) {}
}
