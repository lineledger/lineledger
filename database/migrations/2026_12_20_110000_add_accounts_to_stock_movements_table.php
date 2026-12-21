<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * The accounts each stock movement was posted to, so that editing its document
 * posts it to the same ones whatever the item is set to since.
 *
 * Left empty on existing movements, which is also how they are told apart: a
 * receipt from before 1.6.0 cost quantity × a rounded unit cost.
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('inventory_account_id')->nullable()->after('journal_entry_id')->constrained('accounts')->nullOnDelete();
            $table->foreignId('cogs_account_id')->nullable()->after('inventory_account_id')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        RestartableSchema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('inventory_account_id');
            $table->dropConstrainedForeignId('cogs_account_id');
        });
    }
};
