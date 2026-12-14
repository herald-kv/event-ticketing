<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\IdempotencyRecord;
use App\Models\User;
use App\Services\IdempotencyService;
use App\Support\Idempotency\IdempotencyDecision;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Makes a POST safe to retry: the same Idempotency-Key with the same payload
 * returns the original response, and the same key with a different payload is
 * rejected with 409.
 *
 * Correctness comes from the database (IdempotencyService and unique
 * constraints). The Redis lock is only a fast path that rejects concurrent
 * duplicates early; if Redis is unavailable, requests still behave correctly.
 */
final class EnsureIdempotency
{
    private const string KEY_PATTERN = '/^[A-Za-z0-9_\-:.]{1,100}$/';

    public function __construct(private readonly IdempotencyService $idempotency) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ApiException::idempotencyKeyMissing();
        }

        /** @var User $user */
        $user = $request->user();
        $scope = $request->route()?->getName() ?? $request->path();
        $hash = $this->idempotency->hashPayload($request->all());

        $lock = $this->acquireFastPathLock("idempotency:{$user->id}:{$scope}:{$key}");

        try {
            $claim = $this->idempotency->claim($user->id, $scope, $key, $hash);

            return match ($claim->decision) {
                IdempotencyDecision::Replay => response((string) $claim->record?->response_body, (int) $claim->record?->response_status, [
                    'Content-Type' => 'application/json',
                    'Idempotent-Replayed' => 'true',
                ]),
                IdempotencyDecision::KeyReused => throw ApiException::idempotencyKeyReused(),
                IdempotencyDecision::InProgress => throw ApiException::requestInProgress(),
                IdempotencyDecision::Proceed => $this->run($request, $next, $claim->record, (string) $claim->ownerToken),
            };
        } finally {
            $lock?->release();
        }
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private function run(Request $request, Closure $next, ?IdempotencyRecord $record, string $token): Response
    {
        if ($record === null) {
            throw new \LogicException('A proceeding idempotency claim must carry its record.');
        }

        $response = $next($request);
        $status = $response->getStatusCode();

        // Deterministic outcomes (2xx and business 4xx such as SOLD_OUT) are replayed
        // on retry. Server errors and rate limits are released so the client can retry.
        if ($status >= 500 || $status === 429) {
            $this->idempotency->release($record, $token);
        } else {
            $this->idempotency->complete($record, $token, $status, (string) $response->getContent());
        }

        return $response;
    }

    private function acquireFastPathLock(string $name): ?Lock
    {
        try {
            $lock = Cache::lock($name, IdempotencyService::LEASE_SECONDS);
        } catch (Throwable) {
            return null; // Redis unavailable: the database still guarantees correctness.
        }

        if (! $lock->get()) {
            throw ApiException::requestInProgress();
        }

        return $lock;
    }
}
