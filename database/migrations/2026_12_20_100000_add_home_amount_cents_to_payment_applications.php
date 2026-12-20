<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    private const TABLES = ['receipt_applications', 'bill_payment_applications'];

    /**
     * home_amount_cents: what a foreign-currency payment took off the
     * receivable or payable for this invoice or bill, in home cents. The last
     * payment clears what the others left, so it has to know. Null on a
     * home-currency payment and on one posted before the column existed, which
     * cleared the applied amount at the document's rate.
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            RestartableSchema::table($table, function (Blueprint $blueprint) {
                $blueprint->bigInteger('home_amount_cents')->nullable()->after('amount_cents');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            RestartableSchema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('home_amount_cents');
            });
        }
    }
};
