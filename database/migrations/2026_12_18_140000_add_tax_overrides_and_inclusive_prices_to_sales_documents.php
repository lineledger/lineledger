<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * Lets an invoice, sales receipt or credit memo record tax the way the
     * system that made the sale worked it out (an online shop that already
     * charged its customer):
     *
     *  - tax_override_cents / secondary_tax_override_cents on a line: the exact
     *    tax for the line's first and second tax code. Null means "use the tax
     *    code's computed amount", as on cheque and bill lines.
     *  - prices_include_tax on the document: its lines' prices are gross, and
     *    the tax is taken out of them rather than added on top.
     *
     * Existing documents get null overrides and prices_include_tax = false, so
     * they compute, post and print exactly as before.
     */
    public function up(): void
    {
        foreach (['invoice_lines', 'sales_receipt_lines', 'credit_memo_lines'] as $lineTable) {
            RestartableSchema::table($lineTable, function (Blueprint $table) {
                $table->bigInteger('tax_override_cents')->nullable()->after('line_tax_cents');
                $table->bigInteger('secondary_tax_override_cents')->nullable()->after('secondary_tax_cents');
            });
        }

        foreach (['invoices', 'sales_receipts', 'credit_memos'] as $documentTable) {
            RestartableSchema::table($documentTable, function (Blueprint $table) {
                $table->boolean('prices_include_tax')->default(false)->after('total_cents');
            });
        }
    }

    public function down(): void
    {
        foreach (['invoice_lines', 'sales_receipt_lines', 'credit_memo_lines'] as $lineTable) {
            RestartableSchema::table($lineTable, function (Blueprint $table) {
                $table->dropColumn(['tax_override_cents', 'secondary_tax_override_cents']);
            });
        }

        foreach (['invoices', 'sales_receipts', 'credit_memos'] as $documentTable) {
            RestartableSchema::table($documentTable, function (Blueprint $table) {
                $table->dropColumn('prices_include_tax');
            });
        }
    }
};
