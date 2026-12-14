<?php

declare(strict_types=1);

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Organiser = 'organiser';
    case Attendee = 'attendee';
}
