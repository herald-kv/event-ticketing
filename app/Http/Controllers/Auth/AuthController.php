<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\DTOs\RegisterUserData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

final class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    /**
     * @unauthenticated
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        ['user' => $user, 'token' => $token] = $this->auth->register(RegisterUserData::fromRequest($request));

        return response()->json(['user' => new UserResource($user), 'token' => $token], 201);
    }

    /**
     * @unauthenticated
     */
    public function login(LoginRequest $request): JsonResponse
    {
        ['user' => $user, 'token' => $token] = $this->auth->login(
            $request->string('email')->value(),
            $request->string('password')->value(),
            $request->string('device_name', 'api')->value(),
        );

        return response()->json(['user' => new UserResource($user), 'token' => $token]);
    }

    /**
     * Revokes only the token used for this request.
     */
    public function logout(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $user->tokens()
            ->whereKey(PersonalAccessToken::findToken((string) $request->bearerToken())?->getKey())
            ->delete();

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}
