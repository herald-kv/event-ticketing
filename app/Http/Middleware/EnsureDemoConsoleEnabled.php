<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The demo console and its helpers do not exist (404) unless explicitly enabled,
 * and never in production, whatever the configuration says.
 */
final class EnsureDemoConsoleEnabled
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(app()->isProduction() || ! config('demo.enabled'), 404);

        return $next($request);
    }
}
