<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\IdempotencyRecord;
use App\Support\Idempotency\IdempotencyClaim;
use App\Support\Idempotency\IdempotencyDecision;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Request-level idempotency, decided by the database rather than by Redis.
 *
 * - Ownership is claimed with an INSERT against unique(user_id, scope, key).
 * - A crashed owner's record is taken over with a single compare-and-set UPDATE.
 * - Completion and release are conditional on still owning the record.
 *
 * The booking table's unique(user_id, idempotency_key) remains the final guard,
 * so even a takeover that re-runs a request cannot create a second booking.
 */
final class IdempotencyService
{
    public const int LEASE_SECONDS = 30;

    public const int RETENTION_HOURS = 24;

    public function claim(int $userId, string $scope, string $key, string $requestHash): IdempotencyClaim
    {
        $token = (string) Str::uuid();

        // The insert runs in its own (nested) transaction, so a unique violation
        // never aborts a transaction the caller may have open (PostgreSQL semantics).
        try {
            $record = new IdempotencyRecord;
            DB::transaction(fn () => $record->forceFill([
                'user_id' => $userId,
                'scope' => $scope,
                'key' => $key,
                'request_hash' => $requestHash,
                'status' => IdempotencyRecord::PROCESSING,
                'owner_token' => $token,
                'locked_until' => now()->addSeconds(self::LEASE_SECONDS),
                'expires_at' => now()->addHours(self::RETENTION_HOURS),
            ])->save());

            return new IdempotencyClaim(IdempotencyDecision::Proceed, $record, $token);
        } catch (UniqueConstraintViolationException) {
            // The key exists: decide from the stored record.
        }

        $existing = IdempotencyRecord::query()
            ->where('user_id', $userId)->where('scope', $scope)->where('key', $key)
            ->first();

        if ($existing === null) {
            // Released (5xx) between our insert and this read: the key is free again.
            return $this->claim($userId, $scope, $key, $requestHash);
        }

        if (! hash_equals($existing->request_hash, $requestHash)) {
            return new IdempotencyClaim(IdempotencyDecision::KeyReused, $existing);
        }

        if ($existing->status === IdempotencyRecord::COMPLETED) {
            return new IdempotencyClaim(IdempotencyDecision::Replay, $existing);
        }

        if ($existing->locked_until->isFuture()) {
            return new IdempotencyClaim(IdempotencyDecision::InProgress, $existing);
        }

        return $this->takeOver($existing, $token);
    }

    /**
     * Store the response, but only if this request still owns the record.
     * Returns false when the lease expired and another request took over.
     */
    public function complete(IdempotencyRecord $record, string $ownerToken, int $status, string $body): bool
    {
        return IdempotencyRecord::query()
            ->whereKey($record->id)
            ->where('owner_token', $ownerToken)
            ->where('status', IdempotencyRecord::PROCESSING)
            ->update([
                'status' => IdempotencyRecord::COMPLETED,
                'response_status' => $status,
                'response_body' => $body,
            ]) === 1;
    }

    /**
     * Forget the key after a server error so the client can retry it, again only
     * if this request still owns it.
     */
    public function release(IdempotencyRecord $record, string $ownerToken): void
    {
        IdempotencyRecord::query()
            ->whereKey($record->id)
            ->where('owner_token', $ownerToken)
            ->where('status', IdempotencyRecord::PROCESSING)
            ->delete();
    }

    /**
     * Canonical hash of a request payload: key order does not matter.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function hashPayload(array $payload): string
    {
        return $payload
            |> self::canonicalize(...)
            |> (static fn (array $canonical): string => json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
            |> (static fn (string $json): string => hash('sha256', $json));
    }

    public function prune(): int
    {
        return IdempotencyRecord::query()->where('expires_at', '<', now())->delete();
    }

    /**
     * Compare-and-set: succeeds for exactly one contender, because the WHERE clause
     * still matches only while the previous owner's token is in place and its lease
     * has lapsed.
     */
    private function takeOver(IdempotencyRecord $stale, string $token): IdempotencyClaim
    {
        $won = IdempotencyRecord::query()
            ->whereKey($stale->id)
            ->where('status', IdempotencyRecord::PROCESSING)
            ->where('owner_token', $stale->owner_token)
            ->where('locked_until', '<=', now())
            ->update([
                'owner_token' => $token,
                'locked_until' => now()->addSeconds(self::LEASE_SECONDS),
            ]) === 1;

        return $won
            ? new IdempotencyClaim(IdempotencyDecision::Proceed, $stale->refresh(), $token)
            : new IdempotencyClaim(IdempotencyDecision::InProgress, $stale);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(
            static fn (mixed $item): mixed => is_array($item) ? self::canonicalize($item) : $item,
            $value,
        );
    }
}
