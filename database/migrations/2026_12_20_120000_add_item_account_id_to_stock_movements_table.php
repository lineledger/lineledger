<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * The inventory account the value of a movement's stock went into or came out
 * of, where `inventory_account_id` doesn't say: for a movement from before
 * 1.6.0, the one its item had when it was given another, and for one posted to
 * an account the stock was never in, the one it was in. Voiding one of their
 * documents then knows which account to take the value from. Otherwise empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('item_account_id')->nullable()->after('cogs_account_id')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        RestartableSchema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('item_account_id');
        });
    }
};
