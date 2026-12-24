<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('pay_runs', function (Blueprint $table) {
            // The count someone chose on the pay run form; null = automatic.
            $table->smallInteger('pay_periods_override')->nullable()->after('pay_date');
            // The count the last calculation used (T4127 factor P); null on runs
            // calculated before this column existed.
            $table->smallInteger('pay_periods_per_year')->nullable()->after('pay_periods_override');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('pay_runs', function (Blueprint $table) {
            $table->dropColumn(['pay_periods_override', 'pay_periods_per_year']);
        });
    }
};
