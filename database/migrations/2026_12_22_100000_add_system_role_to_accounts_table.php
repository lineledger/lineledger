<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Which system account employees are owed on, so that it is still found once
 * someone has renamed it. The ones that still have their seeded name are marked
 * here; `accounts:mark-system-roles` looks for those that were renamed, and for
 * the ones an older backup brings back.
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('accounts', function (Blueprint $table) {
            $table->string('system_role', 40)->nullable()->after('is_system');
        });

        DB::table('accounts')
            ->where('is_system', true)
            ->where('subtype', 'current_liability')
            ->where('name', 'Employee Reimbursements Payable')
            ->whereNull('system_role')
            ->update(['system_role' => 'employee_reimbursements']);
    }

    public function down(): void
    {
        RestartableSchema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('system_role');
        });
    }
};
