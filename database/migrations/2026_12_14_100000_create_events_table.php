<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organiser_id')->constrained('users')->restrictOnDelete();
            $table->string('title', 200);
            $table->string('venue', 200);
            $table->dateTime('starts_at');
            $table->unsignedInteger('total_seats');
            $table->unsignedInteger('available_seats');
            $table->unsignedBigInteger('price_paise');
            $table->char('currency', 3)->default('INR');
            $table->string('status', 20)->default('draft');
            $table->string('poster_path')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'starts_at']);
        });

        // Last line of defence: even a bug in application code cannot oversell.
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_available_seats_check
            CHECK (available_seats >= 0 AND available_seats <= total_seats)');
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
