<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A second default tax (e.g. QST beside GST) for customers, vendors and
     * membership levels, as items and accounts already have.
     */
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->foreignId('default_secondary_tax_code_id')->nullable()->after('default_tax_code_id')->constrained('tax_codes')->nullOnDelete();
        });

        Schema::table('membership_levels', function (Blueprint $table) {
            $table->foreignId('default_secondary_tax_code_id')->nullable()->after('default_tax_code_id')->constrained('tax_codes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('membership_levels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_secondary_tax_code_id');
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_secondary_tax_code_id');
        });
    }
};
