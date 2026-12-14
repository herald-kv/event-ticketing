<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

final class TokenController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $currentId = PersonalAccessToken::findToken((string) $request->bearerToken())?->getKey();

        $tokens = $user->tokens()->latest('id')->get()->map(fn (PersonalAccessToken $token): array => [
            'id' => $token->id,
            'name' => $token->name,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(),
            'current' => $token->getKey() === $currentId,
        ]);

        return response()->json(['data' => $tokens]);
    }

    /**
     * Scoped to the caller's own tokens: another user's token id is simply not found (404).
     */
    public function destroy(Request $request, int $tokenId): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->tokens()->whereKey($tokenId)->firstOrFail()->delete();

        return response()->noContent();
    }
}
