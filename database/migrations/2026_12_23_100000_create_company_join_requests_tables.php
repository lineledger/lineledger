<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The email domains whose people an organization lets ask to join.
        RestartableSchema::create('company_join_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('domain')->index();
            $table->timestamps();

            $table->unique(['company_id', 'domain']);
        });

        // One row for each person and organization, gone once they are let in or
        // withdraw. A declined one stays, so they can't ask again.
        RestartableSchema::create('company_join_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('declined_at')->nullable();
            $table->foreignId('declined_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_join_requests');
        Schema::dropIfExists('company_join_domains');
    }
};
