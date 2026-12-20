<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * Why the books refused to post an invoice its recurring schedule was to
     * post by itself (out of stock, a filed tax period, …). It stayed a draft,
     * and its schedule needs attention until the draft is posted or deleted.
     */
    public function up(): void
    {
        RestartableSchema::table('invoices', function (Blueprint $table) {
            $table->text('auto_post_problem')->nullable()->after('recurring_document_id');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('auto_post_problem');
        });
    }
};
