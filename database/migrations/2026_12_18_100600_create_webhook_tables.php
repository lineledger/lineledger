<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An address an organization asked to be called when its records
        // change. `secret` is encrypted (the model's cast) and signs every
        // delivery; `events` is the list it subscribed to (["*"] for all).
        //
        // created_by_* is who set it up: the member, and the API key when one
        // did, who made it or has since pointed it at another address, added
        // events to it or turned it back on. They answer for it: it is sent
        // only what they may read, and it is paused when they lose their access
        // or the key is revoked.
        // updated_by_* is who last changed anything about it.
        //
        // Both tables are excluded from company backups (BackupTableRegistry):
        // a restored copy of an organization must not start calling the
        // original's endpoints.
        RestartableSchema::create('webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_api_key_id')->nullable()->constrained('company_api_keys')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_api_key_id')->nullable()->constrained('company_api_keys')->nullOnDelete();
            $table->string('url', 2048);
            $table->string('description')->nullable();
            $table->text('secret');
            $table->json('events');
            $table->string('status', 20)->default('active');
            // Why it is paused, when LineLedger paused it (its owner lost
            // access, its API key was revoked) rather than a person.
            $table->string('paused_reason')->nullable();
            // Failed attempts in a row, and when the run began; a success puts
            // them back to zero and null.
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('failing_since')->nullable();
            // Attempts in a row that got no HTTP answer at all (a timeout, a
            // refused connection). After a few of them nothing more is sent to
            // the address until held_until; any answer clears both.
            $table->unsignedInteger('unanswered_attempts')->default(0);
            $table->timestamp('held_until')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_failure_reason')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->unsignedInteger('row_version')->default(1);
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'updated_at', 'id']);
            $table->index('created_by_user_id');
            $table->index('created_by_api_key_id');
        });

        // One row per event per endpoint: the log of what was sent, and the
        // queue of what is still to send. `payload` is the exact body, so every
        // retry signs the same bytes; `next_attempt_at` is when a pending
        // delivery is next due. `queued_at` is when it was handed to the queue,
        // null while it waits its turn: only a few of one organization's are
        // queued at a time. `resource` is the API resource the event is about
        // (null for a ping), so the log can be shown to each reader by what they
        // may read.
        RestartableSchema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $table->string('event_id', 40);
            $table->string('event_type', 80);
            $table->string('resource', 40)->nullable();
            $table->text('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('error')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
            $table->index(['company_id', 'status', 'next_attempt_at']);
            $table->index(['company_id', 'queued_at']);
            $table->index(['webhook_endpoint_id', 'id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};
