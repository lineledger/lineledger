<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An upgrade stopped part-way runs this again.
        if (Schema::hasColumn('portal_login_links', 'audience')) {
            return;
        }

        Schema::table('portal_login_links', function (Blueprint $table) {
            // Which portal the link signs in to (PortalAudience). Null on links
            // issued before it was recorded: those open the customer portal only.
            $table->string('audience', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('portal_login_links', function (Blueprint $table) {
            $table->dropColumn('audience');
        });
    }
};
