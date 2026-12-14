<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the fake payment provider should do with a charge (non-production only).
 */
enum SimulatedOutcome: string
{
    case Success = 'success';
    case Fail = 'fail';
    case WrongAmount = 'wrong_amount';
}
