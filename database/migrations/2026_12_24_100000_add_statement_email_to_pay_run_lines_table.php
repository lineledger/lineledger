<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * When, and to which address, a pay statement was last queued for the employee.
     */
    public function up(): void
    {
        RestartableSchema::table('pay_run_lines', function (Blueprint $table) {
            $table->timestamp('statement_emailed_at')->nullable();
            $table->string('statement_emailed_to')->nullable();
        });
    }

    public function down(): void
    {
        RestartableSchema::table('pay_run_lines', function (Blueprint $table) {
            $table->dropColumn(['statement_emailed_at', 'statement_emailed_to']);
        });
    }
};
