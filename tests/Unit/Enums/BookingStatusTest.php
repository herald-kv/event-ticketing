<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Exceptions\InvalidStateTransition;

it('allows only the defined booking transitions', function (BookingStatus $from, BookingStatus $to, bool $allowed): void {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    'held -> confirmed' => [BookingStatus::Held, BookingStatus::Confirmed, true],
    'held -> cancelled' => [BookingStatus::Held, BookingStatus::Cancelled, true],
    'held -> expired' => [BookingStatus::Held, BookingStatus::Expired, true],
    'confirmed -> cancelled' => [BookingStatus::Confirmed, BookingStatus::Cancelled, true],
    'confirmed -> expired' => [BookingStatus::Confirmed, BookingStatus::Expired, false],
    'confirmed -> held' => [BookingStatus::Confirmed, BookingStatus::Held, false],
    'cancelled -> cancelled' => [BookingStatus::Cancelled, BookingStatus::Cancelled, false],
    'expired -> confirmed' => [BookingStatus::Expired, BookingStatus::Confirmed, false],
]);

it('throws on an invalid booking transition', function (): void {
    BookingStatus::Expired->assertCanTransitionTo(BookingStatus::Confirmed);
})->throws(InvalidStateTransition::class, 'Cannot move booking from expired to confirmed.');

it('knows which statuses occupy seats', function (): void {
    expect(BookingStatus::occupying())->toBe([BookingStatus::Held, BookingStatus::Confirmed]);
});
