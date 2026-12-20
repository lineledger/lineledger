<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * An account created by single sign-on has no LineLedger password. Laravel
     * refuses a password sign-in on a null one.
     */
    public function up(): void
    {
        RestartableSchema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        // A password nobody knows: those accounts get back in with a reset.
        DB::table('users')->whereNull('password')->update(['password' => Hash::make(Str::random(64))]);

        RestartableSchema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable(false)->change();
        });
    }
};
