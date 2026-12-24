<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * Every table the REST API exposes as a resource. Keep in step with
     * App\Concerns\HasRowVersion's users (RowVersionCoverageTest).
     *
     * @var list<string>
     */
    private const array TABLES = [
        'accounts', 'assets', 'asset_categories', 'bank_reconciliations', 'bills',
        'bill_payments', 'cheques', 'contacts', 'credit_memos', 'customer_receipts',
        'deposits', 'invoices', 'items', 'journal_entries', 'payment_methods',
        'payment_terms', 'sales_orders', 'stock_adjustments', 'tax_agencies',
        'tax_codes', 'tax_returns', 'tax_return_payments', 'transfers',
    ];

    public function up(): void
    {
        // row_version: a counter that moves on every change to the record or
        // its lines (HasRowVersion), served as the API's ETag and checked
        // against If-Match. The (company_id, updated_at, id) index serves the
        // API's `updated_since` sync, which pages in exactly that order.
        foreach (self::TABLES as $table) {
            RestartableSchema::table($table, function (Blueprint $blueprint) {
                $blueprint->unsignedInteger('row_version')->default(1);
                $blueprint->index(['company_id', 'updated_at', 'id']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            RestartableSchema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropIndex(['company_id', 'updated_at', 'id']);
                $blueprint->dropColumn('row_version');
            });
        }
    }
};
