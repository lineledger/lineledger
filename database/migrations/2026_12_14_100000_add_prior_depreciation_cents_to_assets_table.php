<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Depreciation already in the books before the asset was registered here:
     * carried over from another system, or the whole cost expensed when it was
     * bought. It covers the schedule's earliest months, so automatic
     * depreciation never books it again. Register-only: nothing is posted.
     */
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->bigInteger('prior_depreciation_cents')->default(0)->after('salvage_value_cents');
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn('prior_depreciation_cents');
        });
    }
};
