<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business use of mixed-use expenses (a home phone used 60% for work). An
 * Expense account carries a default percent; a purchase line carries its own,
 * plus the receipt's pre-tax amount, and stores only the business share in its
 * existing amount and tax columns. Null means 100%: not tracked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->decimal('business_use_percent', 5, 2)->nullable()->after('default_secondary_tax_code_id');
        });

        Schema::table('expense_lines', function (Blueprint $table) {
            $table->decimal('business_use_percent', 5, 2)->nullable();
            $table->bigInteger('full_amount_cents')->nullable();
        });

        Schema::table('cheque_lines', function (Blueprint $table) {
            $table->decimal('business_use_percent', 5, 2)->nullable();
            $table->bigInteger('full_amount_cents')->nullable();
        });

        Schema::table('bill_lines', function (Blueprint $table) {
            $table->decimal('business_use_percent', 5, 2)->nullable();
            $table->bigInteger('full_amount_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bill_lines', function (Blueprint $table) {
            $table->dropColumn(['business_use_percent', 'full_amount_cents']);
        });

        Schema::table('cheque_lines', function (Blueprint $table) {
            $table->dropColumn(['business_use_percent', 'full_amount_cents']);
        });

        Schema::table('expense_lines', function (Blueprint $table) {
            $table->dropColumn(['business_use_percent', 'full_amount_cents']);
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('business_use_percent');
        });
    }
};
