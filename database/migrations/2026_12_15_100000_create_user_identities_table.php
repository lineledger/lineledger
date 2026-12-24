<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::create('user_identities', function (Blueprint $table) {
            $table->id();
            // One provider per installation, so one identity per account.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('issuer');
            $table->string('client_id');
            $table->string('subject');
            // SHA-256 of issuer, client and subject, and the only thing an
            // identity is looked up by: a subject is case-sensitive, and MySQL's
            // default collation would match one that differs only by case.
            $table->char('identity_hash', 64)->unique();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_identities');
    }
};
