<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Null means "the country's default" (Letter in Canada and the US, A4
     * elsewhere), so existing organizations need no backfill.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('paper_size', 10)->nullable()->after('locale');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('paper_size');
        });
    }
};
