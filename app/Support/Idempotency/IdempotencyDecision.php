<?php

declare(strict_types=1);

namespace App\Support\Idempotency;

enum IdempotencyDecision
{
    /** This request owns the key and should run. */
    case Proceed;

    /** The key already completed with the same payload: return the stored response. */
    case Replay;

    /** The key was used with a different payload. */
    case KeyReused;

    /** Another request owns the key and its lease has not expired. */
    case InProgress;
}
