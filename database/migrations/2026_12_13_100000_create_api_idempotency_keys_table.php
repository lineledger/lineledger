<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per Idempotency-Key an API key has sent on a POST
        // (HandleIdempotencyKey): claimed before the write runs, then holding
        // the response a retry replays. Kept 24 hours; idempotency:prune
        // deletes expired rows.
        //
        // Ephemeral: excluded from company backups (BackupTableRegistry).
        RestartableSchema::create('api_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_api_key_id')->constrained()->cascadeOnDelete();
            $table->string('key', 255);
            $table->char('fingerprint', 64);
            $table->string('method', 10);
            $table->string('path', 2048);
            $table->string('status', 20);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_headers')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamp('committed_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->unique(['company_api_key_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_idempotency_keys');
    }
};
