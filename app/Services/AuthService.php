<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\RegisterUserData;
use App\Enums\Role;
use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

final class AuthService
{
    /**
     * @return array{user: User, token: string}
     */
    public function register(RegisterUserData $data): array
    {
        $user = new User([
            'name' => $data->name,
            'email' => $data->email,
            'password' => $data->password, // hashed by the model cast
        ]);
        // Set explicitly, never from input: public sign-up is always an attendee.
        $user->role = Role::Attendee;
        $user->save();

        return ['user' => $user, 'token' => $user->createToken($data->deviceName)->plainTextToken];
    }

    /**
     * @return array{user: User, token: string}
     */
    public function login(string $email, string $password, string $deviceName): array
    {
        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();

        // Same error whether the email or the password was wrong: no account enumeration.
        if ($user === null || ! Hash::check($password, $user->password)) {
            throw ApiException::invalidCredentials();
        }

        return ['user' => $user, 'token' => $user->createToken($deviceName)->plainTextToken];
    }
}
