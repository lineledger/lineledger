<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * Every table the REST API exposes as a resource: those of
     * 2026_12_13_110000_add_row_version_to_api_tables and the two that have
     * joined them since. A resource added later creates its own column
     * (MetadataCoverageTest fails on one without).
     *
     * @var list<string>
     */
    private const array TABLES = [
        'accounts', 'assets', 'asset_categories', 'bank_reconciliations', 'bills',
        'bill_payments', 'cheques', 'contacts', 'credit_memos', 'customer_receipts',
        'deposits', 'invoices', 'items', 'journal_entries', 'payment_methods',
        'payment_terms', 'sales_orders', 'sales_receipts', 'stock_adjustments',
        'tax_agencies', 'tax_codes', 'tax_returns', 'tax_return_payments',
        'transfers', 'webhook_endpoints',
    ];

    public function up(): void
    {
        // A small map of an integration's own facts about the record (its order
        // id, its customer id), read and written over the API only. Null is the
        // empty map.
        foreach (self::TABLES as $table) {
            RestartableSchema::table($table, function (Blueprint $blueprint) {
                $blueprint->json('metadata')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            RestartableSchema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('metadata');
            });
        }
    }
};
