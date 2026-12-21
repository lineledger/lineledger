<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * What an official receipt was issued under: the CRA registration number and
     * the place, as the organization's settings had them that day, so printing it
     * again later says the same thing. Null on drafts and on receipts issued
     * before this, which print the organization's current ones.
     */
    public function up(): void
    {
        RestartableSchema::table('donation_receipts', function (Blueprint $table): void {
            $table->string('charity_registration_number')->nullable()->after('issued_date');
            $table->string('issued_place')->nullable()->after('charity_registration_number');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('donation_receipts', function (Blueprint $table): void {
            $table->dropColumn(['charity_registration_number', 'issued_place']);
        });
    }
};
