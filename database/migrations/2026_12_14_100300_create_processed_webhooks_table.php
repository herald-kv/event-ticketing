<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('processed_webhooks', function (Blueprint $table): void {
            $table->id();
            // Duplicate deliveries of the same provider event are detected here.
            $table->string('provider_event_id', 150)->unique();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('outcome', 40);
            $table->dateTime('processed_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_webhooks');
    }
};
