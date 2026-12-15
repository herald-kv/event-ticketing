<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Jobs\GenerateSalesReport;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

beforeEach(fn () => Storage::fake('local'));

it('generates a private CSV report through a queued job', function (): void {
    $event = Event::factory()->create();
    $buyer = User::factory()->create(['name' => 'Asha Rao', 'email' => 'asha@example.test']);
    $booking = Booking::factory()->confirmed()->for($event)->for($buyer)->create(['quantity' => 2, 'amount_paise' => 299_800]);
    Payment::factory()->succeeded()->for($booking)->create(['amount_paise' => 299_800]);
    Booking::factory()->for($event)->create(); // held: excluded from sales
    $admin = admin();
    Sanctum::actingAs($admin);

    $response = postJson("/api/v1/admin/events/{$event->id}/reports")->assertAccepted();

    $report = ReportExport::query()->findOrFail($response->json('data.id'));
    expect($report->status)->toBe(ReportStatus::Ready); // sync queue in tests

    getJson("/api/v1/admin/reports/{$report->id}")->assertOk()->assertJsonPath('data.status', 'ready')
        ->assertJsonMissingPath('data.path');

    $csv = get("/api/v1/admin/reports/{$report->id}/download")->assertOk()->streamedContent();
    $rows = array_map(str_getcsv(...), array_filter(explode("\n", $csv)));

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBe(GenerateSalesReport::HEADER)
        ->and($rows[1][1])->toBe('Asha Rao')
        ->and($rows[1][4])->toBe('2998.00')
        ->and($rows[1][6])->toBe('confirmed')
        ->and($rows[1][7])->toBe('succeeded');
});

it('streams large events in chunks', function (): void {
    $event = Event::factory()->create();
    $user = User::factory()->create();
    Booking::factory()->count(501)->confirmed()->for($event)->for($user)->create();
    $report = ReportExport::factory()->for($event)->create();

    dispatch_sync(new GenerateSalesReport($report->id));

    $lines = array_filter(explode("\n", Storage::disk('local')->get((string) $report->fresh()?->path) ?? ''));
    expect($lines)->toHaveCount(502); // header + 501 rows, across two chunks of 500
});

it('neutralises spreadsheet formulas in user-controlled cells', function (): void {
    $event = Event::factory()->create();
    Booking::factory()->confirmed()->for($event)
        ->for(User::factory()->create(['name' => '=HYPERLINK("http://evil.test")']))->create();
    $report = ReportExport::factory()->for($event)->create();

    dispatch_sync(new GenerateSalesReport($report->id));

    expect(Storage::disk('local')->get((string) $report->fresh()?->path))->toContain("'=HYPERLINK");
});

it('only lets the requesting admin see and download a report', function (): void {
    $report = ReportExport::factory()->create();
    dispatch_sync(new GenerateSalesReport($report->id));

    Sanctum::actingAs(admin()); // a different admin
    getJson("/api/v1/admin/reports/{$report->id}")->assertNotFound();
    get("/api/v1/admin/reports/{$report->id}/download", ['Accept' => 'application/json'])->assertNotFound();

    Sanctum::actingAs($report->admin);
    get("/api/v1/admin/reports/{$report->id}/download")->assertOk();
});

it('is admin only', function (): void {
    $event = Event::factory()->create();
    Sanctum::actingAs(organiser());

    postJson("/api/v1/admin/events/{$event->id}/reports")->assertForbidden();
});

it('refuses downloads until the report is ready', function (): void {
    Queue::fake([GenerateSalesReport::class]);
    $admin = admin();
    Sanctum::actingAs($admin);
    $id = postJson('/api/v1/admin/events/'.Event::factory()->create()->id.'/reports')->assertAccepted()->json('data.id');

    getJson("/api/v1/admin/reports/{$id}/download")->assertConflict()->assertJsonPath('error.code', 'REPORT_NOT_READY');
    Queue::assertPushed(GenerateSalesReport::class);
});

it('marks the report failed when the job gives up', function (): void {
    $report = ReportExport::factory()->create();

    (new GenerateSalesReport($report->id))->failed(new RuntimeException('disk full'));

    expect($report->fresh()?->status)->toBe(ReportStatus::Failed)
        ->and($report->fresh()?->error)->not->toContain('disk full');
});
