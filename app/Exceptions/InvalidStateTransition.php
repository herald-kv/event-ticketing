<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use LogicException;

final class InvalidStateTransition extends LogicException
{
    public static function between(string $subject, string $from, string $to): self
    {
        return new self("Cannot move {$subject} from {$from} to {$to}.");
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => ['code' => 'INVALID_STATE', 'message' => $this->getMessage()],
        ], 409);
    }
}
