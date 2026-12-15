<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Exceptions\InvalidStateTransition;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureDemoConsoleEnabled;
use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\EnsureRole;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [AssignRequestId::class]);

        $middleware->alias([
            'role' => EnsureRole::class,
            'idempotent' => EnsureIdempotency::class,
            'demo' => EnsureDemoConsoleEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Expected client errors (SOLD_OUT, FORBIDDEN, ...) are responses, not incidents:
        // keep them out of the error log.
        $exceptions->dontReport([ApiException::class, InvalidStateTransition::class]);

        // Never echo these back in validation errors or flash them to the session.
        $exceptions->dontFlash(['password', 'password_confirmation', 'current_password', 'token']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        $error = static fn (string $code, string $message, int $status, array $extra = [], array $headers = []): JsonResponse => response()->json(
            ['error' => ['code' => $code, 'message' => $message, ...$extra]],
            $status,
            $headers,
        );

        // One error shape for the whole API: {"error": {"code": "...", "message": "..."}}.
        $exceptions->render(function (ValidationException $e, Request $request) use ($error): ?JsonResponse {
            return $request->is('api/*')
                ? $error('VALIDATION_FAILED', $e->getMessage(), 422, ['fields' => $e->errors()])
                : null;
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($error): ?JsonResponse {
            return $request->is('api/*') ? $error('UNAUTHENTICATED', 'Authentication is required.', 401) : null;
        });

        $exceptions->render(function (InvalidSignatureException $e, Request $request) use ($error): ?JsonResponse {
            return $request->is('api/*') ? $error('INVALID_SIGNATURE', 'This link is invalid or has expired.', 403) : null;
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($error): ?JsonResponse {
            return $request->is('api/*')
                ? $error('TOO_MANY_REQUESTS', 'Too many requests. Slow down.', 429, [], $e->getHeaders())
                : null;
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($error): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            // Generic messages: a 404 must not reveal which model or id was looked up.
            [$code, $message] = match ($e->getStatusCode()) {
                403 => ['FORBIDDEN', 'You are not allowed to perform this action.'],
                404 => ['NOT_FOUND', 'Resource not found.'],
                405 => ['METHOD_NOT_ALLOWED', 'Method not allowed.'],
                default => ['HTTP_ERROR', $e->getMessage() !== '' ? $e->getMessage() : 'Request failed.'],
            };

            return $error($code, $message, $e->getStatusCode(), [], $e->getHeaders());
        });
    })->create();
