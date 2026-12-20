<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An employee gets one T4 per province of employment, so a filing can hold
        // several slips for the same person. Filings already finalized hold one
        // slip each and keep an empty province.
        Schema::table('payroll_slip_filing_lines', function (Blueprint $table) {
            $table->string('province', 2)->default('')->after('contact_id');
        });

        // The new key goes in first: MySQL needs an index on
        // payroll_slip_filing_id for its foreign key.
        Schema::table('payroll_slip_filing_lines', function (Blueprint $table) {
            $table->unique(['payroll_slip_filing_id', 'contact_id', 'province'], 'payroll_slip_filing_lines_slip_unique');
        });

        Schema::table('payroll_slip_filing_lines', function (Blueprint $table) {
            $table->dropUnique('payroll_slip_filing_lines_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_slip_filing_lines', function (Blueprint $table) {
            $table->unique(['payroll_slip_filing_id', 'contact_id'], 'payroll_slip_filing_lines_unique');
        });

        Schema::table('payroll_slip_filing_lines', function (Blueprint $table) {
            $table->dropUnique('payroll_slip_filing_lines_slip_unique');
        });

        Schema::table('payroll_slip_filing_lines', function (Blueprint $table) {
            $table->dropColumn('province');
        });
    }
};
