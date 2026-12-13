<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An Income / Expense account can carry two default taxes (e.g. GST + QST in
 * Quebec), mirroring the two default-tax slots on items and the primary /
 * secondary tax slots on document lines. Both prefill a line when the account
 * is picked on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->foreignId('default_secondary_tax_code_id')->nullable()->after('default_tax_code_id')->constrained('tax_codes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_secondary_tax_code_id');
        });
    }
};
