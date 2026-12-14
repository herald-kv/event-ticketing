<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Exceptions\ApiException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Broad, route-level role gate, e.g. `role:organiser` or `role:admin`.
 * Ownership of individual resources is checked by Policies, not here.
 */
final class EnsureRole
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $allowed = array_map(static fn (string $role): Role => Role::from($role), $roles);

        if (! $user instanceof User || ! $user->hasRole(...$allowed)) {
            throw ApiException::forbidden();
        }

        return $next($request);
    }
}
