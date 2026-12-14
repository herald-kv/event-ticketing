<?php

declare(strict_types=1);

use App\Support\EnvironmentValidator;

it('passes when every required variable is set', function (): void {
    expect((new EnvironmentValidator)->missing())->toBe([]);
});

it('reports missing variables by name only', function (): void {
    config()->set('services.payments.webhook_secret', '');

    $validator = new EnvironmentValidator;

    expect($validator->missing())->toBe(['PAYMENT_WEBHOOK_SECRET'])
        ->and(fn () => $validator->assertValid())
        ->toThrow(RuntimeException::class, 'Missing required environment variables: PAYMENT_WEBHOOK_SECRET');
});

it('validates web requests and worker commands but not maintenance commands', function (
    bool $console,
    ?string $command,
    bool $expected,
): void {
    expect((new EnvironmentValidator)->shouldValidate($console, $command))->toBe($expected);
})->with([
    'web request' => [false, null, true],
    'queue worker' => [true, 'queue:work', true],
    'scheduler' => [true, 'schedule:work', true],
    'key:generate' => [true, 'key:generate', false],
    'migrate' => [true, 'migrate', false],
]);
