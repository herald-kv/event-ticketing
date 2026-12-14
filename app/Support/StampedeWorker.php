<?php

declare(strict_types=1);

namespace App\Support;

use App\DTOs\HoldTicketsData;
use App\DTOs\WebhookPayload;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\BookingService;
use App\Services\IdempotencyService;
use App\Services\WebhookService;
use Closure;
use Throwable;

/**
 * Runs inside a separate PHP process (with its own database connection) for the
 * concurrency demo and tests. Every process waits for a shared start time, so
 * the requests hit the event row lock together.
 *
 * The task factories live here, in an autoloadable class, because a closure is
 * serialised with its class scope and the child process must be able to load it.
 */
final class StampedeWorker
{
    /**
     * @return Closure(): array{user_id: int, ok: bool, code: string|null, booking_id: int|null, waited_ms: int}
     */
    public static function holdTask(int $userId, int $eventId, int $quantity, string $idempotencyKey, float $startAt): Closure
    {
        return static function () use ($userId, $eventId, $quantity, $idempotencyKey, $startAt): array {
            return self::attempt($userId, $eventId, $quantity, $idempotencyKey, $startAt);
        };
    }

    /**
     * @return Closure(): string the IdempotencyDecision case name
     */
    public static function claimTask(int $userId, string $scope, string $key, string $hash, float $startAt): Closure
    {
        return static function () use ($userId, $scope, $key, $hash, $startAt): string {
            self::waitUntil($startAt);

            return app(IdempotencyService::class)->claim($userId, $scope, $key, $hash)->decision->name;
        };
    }

    /**
     * @return Closure(): string the WebhookOutcome value
     */
    public static function webhookTask(WebhookPayload $payload, float $startAt): Closure
    {
        return static function () use ($payload, $startAt): string {
            self::waitUntil($startAt);

            return app(WebhookService::class)->handle($payload)->value;
        };
    }

    /**
     * @return Closure(): bool whether this process expired the hold
     */
    public static function expireTask(int $bookingId, float $startAt): Closure
    {
        return static function () use ($bookingId, $startAt): bool {
            self::waitUntil($startAt);

            return app(BookingService::class)->expire($bookingId);
        };
    }

    /**
     * @return array{user_id: int, ok: bool, code: string|null, booking_id: int|null, waited_ms: int}
     */
    public static function attempt(int $userId, int $eventId, int $quantity, string $idempotencyKey, float $startAt): array
    {
        self::waitUntil($startAt);
        $started = hrtime(true);

        try {
            $booking = app(BookingService::class)->hold(
                User::query()->findOrFail($userId),
                new HoldTicketsData($eventId, $quantity, $idempotencyKey),
            );

            return self::result($userId, true, null, $booking->id, $started);
        } catch (ApiException $e) {
            return self::result($userId, false, $e->errorCode, null, $started);
        } catch (Throwable $e) {
            return self::result($userId, false, $e::class, null, $started);
        }
    }

    public static function waitUntil(float $startAt): void
    {
        while (microtime(true) < $startAt) {
            usleep(500);
        }
    }

    /**
     * @return array{user_id: int, ok: bool, code: string|null, booking_id: int|null, waited_ms: int}
     */
    private static function result(int $userId, bool $ok, ?string $code, ?int $bookingId, int|float $started): array
    {
        return [
            'user_id' => $userId,
            'ok' => $ok,
            'code' => $code,
            'booking_id' => $bookingId,
            'waited_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ];
    }
}
