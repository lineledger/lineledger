<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desktop edition only (DesktopServiceProvider loads this folder): a server's
 * database never has this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desktop_recovery_codes', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desktop_recovery_codes');
    }
};
