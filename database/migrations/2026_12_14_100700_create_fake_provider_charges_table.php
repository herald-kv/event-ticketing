<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Simulation only: the payment provider's own record of charges, keyed by
     * the idempotency key we send, the way real providers deduplicate retries.
     */
    public function up(): void
    {
        Schema::create('fake_provider_charges', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 64)->unique();
            $table->string('transaction_id', 100)->unique();
            $table->unsignedBigInteger('amount_paise');
            $table->char('currency', 3);
            $table->string('outcome', 20);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fake_provider_charges');
    }
};
