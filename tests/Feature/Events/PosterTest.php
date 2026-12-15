<?php

declare(strict_types=1);

use App\Models\Event;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travel;

/**
 * An organiser's event, with the organiser authenticated and storage faked.
 */
function posterEvent(): Event
{
    Storage::fake('local');
    $organiser = organiser();
    Sanctum::actingAs($organiser);

    return Event::factory()->for($organiser, 'organiser')->create();
}

/**
 * @return TestResponse<Response>
 */
function uploadPoster(Event $event, UploadedFile $file): TestResponse
{
    return post("/api/v1/events/{$event->id}/poster", ['poster' => $file], ['Accept' => 'application/json']);
}

it('stores a valid poster privately and returns a temporary signed url', function (): void {
    $event = posterEvent();

    $response = uploadPoster($event, UploadedFile::fake()->image('poster.jpg', 800, 1200))->assertOk();

    $path = (string) $event->fresh()?->poster_path;
    $url = (string) $response->json('data.poster_url');

    expect($path)->toStartWith('posters/')
        ->and((string) $response->getContent())->not->toContain($path)
        ->and($url)->toContain('signature=')->toContain('expires=');
    Storage::disk('local')->assertExists($path);

    get($url)->assertOk();
});

it('rejects a non-image file even with an image extension', function (): void {
    $event = posterEvent();
    $fake = UploadedFile::fake()->createWithContent('poster.png', "<?php echo 'not an image';");

    uploadPoster($event, $fake)
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['fields' => ['poster']]]);

    expect($event->fresh()?->poster_path)->toBeNull();
});

it('rejects oversized posters', function (): void {
    uploadPoster(posterEvent(), UploadedFile::fake()->image('poster.jpg', 800, 800)->size(3 * 1024))
        ->assertUnprocessable();
});

it('refuses tampered and expired poster urls', function (): void {
    $event = posterEvent();
    $url = (string) uploadPoster($event, UploadedFile::fake()->image('poster.png', 400, 400))->json('data.poster_url');

    get((string) preg_replace('/signature=[^&]+/', 'signature=forged', $url))
        ->assertForbidden()->assertJsonPath('error.code', 'INVALID_SIGNATURE');

    $other = Event::factory()->create();
    get(str_replace("/posters/{$event->id}", "/posters/{$other->id}", $url))->assertForbidden();

    travel(16)->minutes();
    get($url)->assertForbidden();
});

it('does not let another organiser upload a poster', function (): void {
    $event = posterEvent();
    Sanctum::actingAs(organiser());

    uploadPoster($event, UploadedFile::fake()->image('poster.jpg', 400, 400))->assertForbidden();
});
