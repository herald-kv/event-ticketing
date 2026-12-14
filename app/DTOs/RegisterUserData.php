<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Http\Requests\Auth\RegisterRequest;

/**
 * Deliberately has no role: registration can only ever create an attendee.
 */
final readonly class RegisterUserData
{
    public function __construct(
        public string $name,
        public string $email,
        public string $password,
        public string $deviceName,
    ) {}

    public static function fromRequest(RegisterRequest $request): self
    {
        return new self(
            name: $request->string('name')->trim()->value(),
            email: $request->string('email')->lower()->trim()->value(),
            password: $request->string('password')->value(),
            deviceName: $request->string('device_name', 'api')->value(),
        );
    }
}
