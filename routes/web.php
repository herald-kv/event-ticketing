<?php

declare(strict_types=1);

use App\Http\Controllers\Demo\DemoController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Local-only demo console (404 unless DEMO_CONSOLE_ENABLED=true and not production).
Route::get('/demo', [DemoController::class, 'page'])->middleware('demo')->name('demo');
