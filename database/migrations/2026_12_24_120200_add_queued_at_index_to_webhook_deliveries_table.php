<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Counting the deliveries on the queue, whichever organization's they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->index('queued_at');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->dropIndex(['queued_at']);
        });
    }
};
