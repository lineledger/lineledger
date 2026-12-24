<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::create('sso_sessions', function (Blueprint $table) {
            $table->id();
            // SHA-256 of the random reference the browser's session holds. The
            // session is the only thing that knows it, whatever its driver.
            $table->char('reference_hash', 64)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('issuer');
            // Who signed in (UserIdentity::hashFor) and, when the provider says,
            // which of its sessions: what a provider's logout names.
            $table->char('identity_hash', 64)->index();
            $table->char('sid_hash', 64)->nullable()->index();
            // Sent back to the provider as id_token_hint when they log out here.
            $table->mediumText('id_token');
            $table->timestamp('last_seen_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sso_sessions');
    }
};
