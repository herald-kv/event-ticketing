<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per payment attempt.
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('attempt_no');
            // Sent to the provider: a retried request with the same key never charges twice.
            $table->string('idempotency_key', 64)->unique();
            $table->string('provider_transaction_id', 100)->nullable()->unique();
            $table->unsignedBigInteger('amount_paise');
            $table->char('currency', 3)->default('INR');
            $table->string('status', 20);
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->timestamps();

            $table->unique(['booking_id', 'attempt_no']);

            // MySQL has no partial unique indexes. These generated columns are NULL
            // unless the row is in the guarded state, and NULLs never collide, so:
            //   - at most ONE succeeded payment per booking (no double charge)
            //   - at most ONE pending (in-flight) attempt per booking
            $table->unsignedBigInteger('success_guard')->nullable()
                ->storedAs("IF(status = 'succeeded', booking_id, NULL)")->unique();
            $table->unsignedBigInteger('pending_guard')->nullable()
                ->storedAs("IF(status = 'pending', booking_id, NULL)")->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
