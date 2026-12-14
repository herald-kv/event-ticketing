<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\IdempotencyService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('idempotency:prune')]
#[Description('Delete idempotency records past their retention window')]
final class PruneIdempotencyRecords extends Command
{
    public function handle(IdempotencyService $idempotency): int
    {
        $this->components->info("Pruned {$idempotency->prune()} idempotency records.");

        return self::SUCCESS;
    }
}
