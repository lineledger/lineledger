<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * The organization's other email addresses, beside its main one.
     */
    public function up(): void
    {
        RestartableSchema::table('companies', function (Blueprint $table) {
            $table->json('additional_emails')->nullable()->after('email');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('companies', function (Blueprint $table) {
            $table->dropColumn('additional_emails');
        });
    }
};
