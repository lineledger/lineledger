<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per connection a member approved on the connect screen
        // (/connect/authorize): the one-time code the app swaps for an API key
        // at POST /api/v1/connect/token, kept only as a SHA-256 hash, with what
        // was approved. A code lasts 10 minutes and works once; the daily
        // connect:prune deletes expired rows.
        //
        // Ephemeral: excluded from company backups (BackupTableRegistry).
        RestartableSchema::create('api_connect_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // Who approved it: the key is theirs, and capped at what they may do.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            // PKCE (S256): base64url(SHA-256(code_verifier)), as the app sent it.
            $table->string('code_challenge', 128);
            // Where the code was sent. The exchange must name it again, exactly.
            $table->string('redirect_uri', 2048);
            $table->string('app_name', 80);
            $table->json('abilities');
            $table->timestamp('expires_at')->index();
            $table->timestamp('used_at')->nullable();
            // The key the code was swapped for, so the same exchange made a
            // second time can revoke it.
            $table->foreignId('company_api_key_id')->nullable()->constrained('company_api_keys')->nullOnDelete();
            $table->timestamps();
        });

        // Where a key made through the connect screen was sent (the host of the
        // app's redirect address), shown beside it under Settings → Security.
        // Null for a key someone created by hand.
        RestartableSchema::table('company_api_keys', function (Blueprint $table) {
            $table->string('connected_app_host', 255)->nullable()->after('label');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('company_api_keys', function (Blueprint $table) {
            $table->dropColumn('connected_app_host');
        });

        Schema::dropIfExists('api_connect_codes');
    }
};
