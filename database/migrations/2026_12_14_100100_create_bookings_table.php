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
        Schema::create('bookings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->string('status', 20);
            // Price is locked in when the hold is created; later price changes do not apply.
            $table->unsignedBigInteger('amount_paise');
            $table->char('currency', 3)->default('INR');
            $table->dateTime('hold_expires_at')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('expired_at')->nullable();
            $table->timestamps();

            // Final guard: one booking per user per Idempotency-Key, whatever happens upstream.
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['status', 'hold_expires_at']);
            $table->index(['event_id', 'status']);
        });

        DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_quantity_check CHECK (quantity > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
