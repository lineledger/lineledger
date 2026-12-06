<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Null means "follow each document's language" (1 234,56 $ in French,
     * $1,234.56 in English), so existing organizations need no backfill.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('money_format', 20)->nullable()->after('paper_size');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('money_format');
        });
    }
};
