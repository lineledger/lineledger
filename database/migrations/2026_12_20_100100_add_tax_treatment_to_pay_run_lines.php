<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Federal and provincial tax treatment, apart. Null on rows calculated
        // before these columns existed: is_taxable then covers both.
        Schema::table('pay_run_line_earnings', function (Blueprint $table) {
            $table->boolean('taxable_federal')->nullable()->after('is_taxable');
            $table->boolean('taxable_provincial')->nullable()->after('taxable_federal');
        });

        // Pay and benefits that count for the workers' compensation levy, before
        // the annual maximum. Null on lines calculated before it was recorded,
        // where it was the gross.
        Schema::table('pay_run_lines', function (Blueprint $table) {
            $table->bigInteger('wc_assessable_cents')->nullable()->after('wc_employer_computed_cents');
        });
    }

    public function down(): void
    {
        Schema::table('pay_run_lines', function (Blueprint $table) {
            $table->dropColumn('wc_assessable_cents');
        });

        Schema::table('pay_run_line_earnings', function (Blueprint $table) {
            $table->dropColumn(['taxable_federal', 'taxable_provincial']);
        });
    }
};
