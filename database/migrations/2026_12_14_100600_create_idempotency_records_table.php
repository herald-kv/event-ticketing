<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 100);
            $table->string('key', 100);
            $table->string('request_hash', 64); // varchar: Postgres pads char(n) with spaces
            $table->string('status', 20);
            // Which request currently owns the key. Changed only by compare-and-set.
            $table->char('owner_token', 36);
            $table->dateTime('locked_until');
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->dateTime('expires_at')->index();
            $table->timestamps();

            $table->unique(['user_id', 'scope', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_records');
    }
};
