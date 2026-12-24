<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('portal_login_links', function (Blueprint $table) {
            // Which portal the link signs in to (PortalAudience). Null on links
            // issued before it was recorded: those open the customer portal only.
            $table->string('audience', 20)->nullable();
        });
    }

    public function down(): void
    {
        RestartableSchema::table('portal_login_links', function (Blueprint $table) {
            $table->dropColumn('audience');
        });
    }
};
