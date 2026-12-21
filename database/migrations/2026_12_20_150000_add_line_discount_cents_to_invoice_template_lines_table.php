<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * A template line's discount held as an amount instead of a percentage, as on an
 * invoice line. Zero on the templates saved before it existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('invoice_template_lines', function (Blueprint $table) {
            $table->integer('line_discount_cents')->default(0)->after('unit_price_cents');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('invoice_template_lines', function (Blueprint $table) {
            $table->dropColumn('line_discount_cents');
        });
    }
};
