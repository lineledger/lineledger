<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * What is left of a FIFO layer, in cents, as posted to the ledger: 3 units
     * for $10.00 are worth $10.00, not 3 × $3.33. Null on layers written
     * before the column existed (and in older backups), which are still valued
     * at quantity × unit cost.
     */
    public function up(): void
    {
        RestartableSchema::table('stock_layers', function (Blueprint $table) {
            $table->bigInteger('value_remaining_cents')->nullable()->after('unit_cost_cents');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('stock_layers', function (Blueprint $table) {
            $table->dropColumn('value_remaining_cents');
        });
    }
};
