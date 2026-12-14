<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\StatsController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\TokenController;
use App\Http\Controllers\Bookings\BookingController;
use App\Http\Controllers\Bookings\CancelBookingController;
use App\Http\Controllers\Demo\DemoController;
use App\Http\Controllers\Events\OrganiserEventController;
use App\Http\Controllers\Events\PosterController;
use App\Http\Controllers\Events\PublicEventController;
use App\Http\Controllers\Payments\PaymentController;
use App\Http\Controllers\Payments\PaymentWebhookController;
use App\Http\Controllers\Waitlist\WaitlistController;
use App\Http\Middleware\VerifyWebhookSignature;
use Illuminate\Support\Facades\Route;

// --- Public -----------------------------------------------------------------
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register')->name('auth.register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');

Route::middleware('throttle:public')->group(function (): void {
    Route::get('/events', [PublicEventController::class, 'index'])->name('events.index');
    Route::get('/events/{event}', [PublicEventController::class, 'show'])->whereNumber('event')->name('events.show');
});

Route::get('/posters/{event}', [PosterController::class, 'show'])
    ->whereNumber('event')->middleware('signed')->name('posters.show');

// Payment provider callbacks: authenticated by HMAC signature, not by a user token.
Route::post('/webhooks/payments', PaymentWebhookController::class)
    ->middleware(['throttle:webhooks', VerifyWebhookSignature::class])->name('webhooks.payments');

// Demo console helpers: local only (404 otherwise). They cover only what a browser
// cannot do itself; every user action in the console goes through the real API above/below.
Route::middleware('demo')->prefix('demo')->name('demo.')->group(function (): void {
    Route::post('/stampede/prepare', [DemoController::class, 'prepareStampede'])->name('stampede.prepare');
    Route::post('/stampede/processes', [DemoController::class, 'processStampede'])->name('stampede.processes');
    Route::get('/events/{event}/inventory', [DemoController::class, 'inventory'])->whereNumber('event')->name('inventory');
    Route::post('/bookings/{booking}/expire-hold', [DemoController::class, 'expireHold'])->whereNumber('booking')->name('expire-hold');
    Route::post('/payments/{payment}/webhook', [DemoController::class, 'webhook'])->whereNumber('payment')->name('webhook');
});

// --- Authenticated ----------------------------------------------------------
Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('/me', [AuthController::class, 'me'])->name('auth.me');
    Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
    Route::delete('/tokens/{tokenId}', [TokenController::class, 'destroy'])->whereNumber('tokenId')->name('tokens.destroy');

    // Organisers: broad role gate here; ownership is enforced by EventPolicy.
    Route::middleware('role:organiser')->group(function (): void {
        Route::get('/organiser/events', [OrganiserEventController::class, 'index'])->name('organiser.events.index');
        Route::post('/events', [OrganiserEventController::class, 'store'])->name('events.store');
        Route::patch('/events/{event}', [OrganiserEventController::class, 'update'])->whereNumber('event')->name('events.update');
        Route::post('/events/{event}/publish', [OrganiserEventController::class, 'publish'])->whereNumber('event')->name('events.publish');
        Route::post('/events/{event}/poster', [OrganiserEventController::class, 'uploadPoster'])->whereNumber('event')->name('events.poster');
    });

    // Attendees: ownership of each booking is enforced by BookingPolicy (404 otherwise).
    Route::middleware('role:attendee')->group(function (): void {
        Route::get('/bookings', [BookingController::class, 'index'])->name('bookings.index');
        Route::get('/bookings/{booking}', [BookingController::class, 'show'])->whereNumber('booking')->name('bookings.show');
        Route::post('/bookings', [BookingController::class, 'store'])
            ->middleware(['throttle:bookings', 'idempotent'])->name('bookings.store');
        Route::post('/bookings/{booking}/pay', [PaymentController::class, 'store'])
            ->whereNumber('booking')->middleware('throttle:bookings')->name('bookings.pay');
        Route::post('/bookings/{booking}/cancel', CancelBookingController::class)
            ->whereNumber('booking')->name('bookings.cancel');

        Route::post('/events/{event}/waitlist', [WaitlistController::class, 'store'])->whereNumber('event')->name('waitlist.join');
        Route::delete('/events/{event}/waitlist', [WaitlistController::class, 'destroy'])->whereNumber('event')->name('waitlist.leave');
    });

    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/stats', StatsController::class)->name('stats');
        Route::post('/events/{event}/reports', [ReportController::class, 'store'])->whereNumber('event')->name('reports.store');
        Route::get('/reports/{report}', [ReportController::class, 'show'])->whereNumber('report')->name('reports.show');
        Route::get('/reports/{report}/download', [ReportController::class, 'download'])->whereNumber('report')->name('reports.download');
    });
});
