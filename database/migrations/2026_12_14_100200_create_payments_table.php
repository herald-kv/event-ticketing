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
        });

        // Partial unique indexes: only rows in the guarded state take part, so
        //   - at most ONE succeeded payment per booking (no double charge)
        //   - at most ONE pending (in-flight) attempt per booking
        DB::statement("CREATE UNIQUE INDEX payments_one_success_per_booking ON payments (booking_id) WHERE status = 'succeeded'");
        DB::statement("CREATE UNIQUE INDEX payments_one_pending_per_booking ON payments (booking_id) WHERE status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
