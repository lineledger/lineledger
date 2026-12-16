<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * suggested_invoice_allocations: the open invoices an inflow is offered (or
     * chosen) to pay, [{invoice_id, amount_cents}, …]. One invoice is a list of
     * one. The amounts may come to less than the line; the rest stays on the
     * customer's account as credit.
     *
     * rejected_journal_entry_ids: entries someone said this line is not, so
     * For Review doesn't offer them again.
     *
     * Neither is queried beyond null / not-null (no JSON predicates).
     */
    public function up(): void
    {
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->json('suggested_invoice_allocations')->nullable()->after('suggested_bill_allocations');
            $table->json('rejected_journal_entry_ids')->nullable()->after('matched_journal_line_id');
        });
    }

    public function down(): void
    {
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->dropColumn(['suggested_invoice_allocations', 'rejected_journal_entry_ids']);
        });
    }
};
