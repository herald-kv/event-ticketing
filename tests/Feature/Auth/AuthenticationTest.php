<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

$registration = [
    'name' => 'Asha Rao',
    'email' => 'Asha@Example.test',
    'password' => 'secret-pass-123',
    'password_confirmation' => 'secret-pass-123',
];

it('registers an attendee and returns a token', function () use ($registration): void {
    $response = postJson('/api/v1/register', $registration)->assertCreated();

    $user = User::query()->sole();
    expect($response->json('user.role'))->toBe('attendee')
        ->and($response->json('token'))->toBeString()
        ->and($user->email)->toBe('asha@example.test')
        ->and($user->role)->toBe(Role::Attendee)
        ->and(Hash::check('secret-pass-123', $user->password))->toBeTrue()
        ->and($user->password)->not->toBe('secret-pass-123');
});

it('ignores any role sent during registration', function (string $role) use ($registration): void {
    postJson('/api/v1/register', [...$registration, 'role' => $role])
        ->assertCreated()
        ->assertJsonPath('user.role', 'attendee');

    expect(User::query()->sole()->role)->toBe(Role::Attendee);
})->with(['admin', 'organiser']);

it('rejects duplicate emails and weak passwords', function () use ($registration): void {
    User::factory()->create(['email' => 'asha@example.test']);

    postJson('/api/v1/register', [...$registration, 'email' => 'asha@example.test'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['fields' => ['email']]]);

    postJson('/api/v1/register', [...$registration, 'email' => 'new@example.test', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['fields' => ['password']]]);
});

it('logs in with valid credentials', function (): void {
    User::factory()->create(['email' => 'org@example.test', 'role' => Role::Organiser]);

    postJson('/api/v1/login', ['email' => 'org@example.test', 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('user.role', 'organiser')
        ->assertJsonStructure(['token']);
});

it('rejects invalid credentials with the same error for unknown emails', function (string $email, string $password): void {
    User::factory()->create(['email' => 'known@example.test']);

    postJson('/api/v1/login', ['email' => $email, 'password' => $password])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
})->with([
    'wrong password' => ['known@example.test', 'not-the-password'],
    'unknown email' => ['nobody@example.test', 'password'],
]);

it('rate limits login attempts per email', function (): void {
    User::factory()->create(['email' => 'target@example.test']);

    foreach (range(1, 5) as $_) {
        postJson('/api/v1/login', ['email' => 'target@example.test', 'password' => 'wrong'])->assertUnauthorized();
    }

    postJson('/api/v1/login', ['email' => 'target@example.test', 'password' => 'wrong'])
        ->assertTooManyRequests()
        ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS')
        ->assertHeader('Retry-After');
});

it('requires authentication for protected routes', function (): void {
    getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('logs out by revoking only the current token', function (): void {
    $user = User::factory()->create();
    $current = $user->createToken('laptop')->plainTextToken;
    $user->createToken('phone');

    postJson('/api/v1/logout', [], ['Authorization' => "Bearer {$current}"])->assertNoContent();

    expect($user->tokens()->pluck('name')->all())->toBe(['phone']);
});

it('lists the users own tokens and marks the current one', function (): void {
    $user = User::factory()->create();
    $current = $user->createToken('laptop')->plainTextToken;
    $user->createToken('phone');
    User::factory()->create()->createToken('someone-else');

    getJson('/api/v1/tokens', ['Authorization' => "Bearer {$current}"])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'phone')
        ->assertJsonPath('data.0.current', false)
        ->assertJsonPath('data.1.current', true);
});

it('revokes one of the users own tokens', function (): void {
    $user = User::factory()->create();
    $user->createToken('phone');
    Sanctum::actingAs($user);

    deleteJson('/api/v1/tokens/'.$user->tokens()->sole()->id)->assertNoContent();

    expect($user->tokens()->count())->toBe(0);
});

it('cannot revoke another users token', function (): void {
    $victim = User::factory()->create();
    $victim->createToken('victim-phone');
    Sanctum::actingAs(User::factory()->create());

    deleteJson('/api/v1/tokens/'.$victim->tokens()->sole()->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    expect($victim->tokens()->count())->toBe(1);
});

it('restricts routes by role', function (Role $role, int $status): void {
    Route::middleware(['api', 'auth:sanctum', 'role:organiser'])->get('/api/v1/_test/organiser-only', fn (): string => 'ok');
    Sanctum::actingAs(User::factory()->create(['role' => $role]));

    getJson('/api/v1/_test/organiser-only')->assertStatus($status);
})->with([
    'organiser allowed' => [Role::Organiser, 200],
    'attendee forbidden' => [Role::Attendee, 403],
    'admin forbidden' => [Role::Admin, 403],
]);
