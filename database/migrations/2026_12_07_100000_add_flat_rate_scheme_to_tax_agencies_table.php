<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HMRC's Flat Rate Scheme belongs to the VAT registration, so it lives on the
 * agency: the rates the business has been on (each from a date, in basis
 * points) and the day it left, plus the two accounts a filed return posts to —
 * income for the flat rate VAT less the VAT charged on sales, and an expense
 * for the input VAT the scheme does not let it reclaim.
 *
 * `flat_rate_scheme` holds no row ids: {"rates":[{"from":"2026-04-01",
 * "basis_points":1650}],"left_on":null}. Null means the agency is not on the
 * scheme.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tax_agencies', function (Blueprint $table) {
            $table->json('flat_rate_scheme')->nullable()->after('payable_account_id');
            $table->foreignId('flat_rate_income_account_id')->nullable()->after('flat_rate_scheme')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('flat_rate_expense_account_id')->nullable()->after('flat_rate_income_account_id')->constrained('accounts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tax_agencies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('flat_rate_income_account_id');
            $table->dropConstrainedForeignId('flat_rate_expense_account_id');
            $table->dropColumn('flat_rate_scheme');
        });
    }
};
