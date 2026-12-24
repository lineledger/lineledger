<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Whether a restore was started from the command line. The restore itself runs
 * on the queue, and only the operator's may match any user on the server.
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('company_restores', function (Blueprint $table): void {
            $table->boolean('from_console')->default(false)->after('requested_by_user_id');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('company_restores', function (Blueprint $table): void {
            $table->dropColumn('from_console');
        });
    }
};
