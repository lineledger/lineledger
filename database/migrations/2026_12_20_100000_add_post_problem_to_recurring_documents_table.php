<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Why the last invoice a schedule was to post by itself was left as a draft
     * (out of stock, a filed tax period, …). Cleared when one posts again.
     */
    public function up(): void
    {
        Schema::table('recurring_documents', function (Blueprint $table) {
            $table->text('post_problem')->nullable()->after('paused_reason');
        });
    }

    public function down(): void
    {
        Schema::table('recurring_documents', function (Blueprint $table) {
            $table->dropColumn('post_problem');
        });
    }
};
