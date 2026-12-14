<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A fixed text added after the counter on new invoice numbers ("/026" gives
     * "877/026"). Null keeps the default numbering, which continues the last
     * invoice number in its own format.
     */
    public function up(): void
    {
        Schema::table('invoice_settings', function (Blueprint $table) {
            $table->string('number_suffix', 20)->nullable()->after('default_sales_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_settings', function (Blueprint $table) {
            $table->dropColumn('number_suffix');
        });
    }
};
