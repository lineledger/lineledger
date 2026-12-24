<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * Sales receipts join the tables the REST API serves, so they get what
     * 2026_12_13_110000_add_row_version_to_api_tables gave the others:
     * row_version (the ETag, checked against If-Match) and the index the
     * `updated_since` sync pages by.
     */
    public function up(): void
    {
        RestartableSchema::table('sales_receipts', function (Blueprint $table) {
            $table->unsignedInteger('row_version')->default(1);
            $table->index(['company_id', 'updated_at', 'id']);
        });
    }

    public function down(): void
    {
        RestartableSchema::table('sales_receipts', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'updated_at', 'id']);
            $table->dropColumn('row_version');
        });
    }
};
