<?php

use App\Support\Database\RestartableSchema;
use App\Support\Sales\DocumentDiscount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * How an invoice's discount on the whole document was treated: true when its tax is
 * worked out on the discounted amounts, false when it was worked out on the amounts
 * before the discount, as it was before 1.6.0.
 *
 * Existing invoices keep their tax, so the default is false: it also covers an
 * invoice restored from a backup made before this column existed. Every invoice
 * saved from now on sets it ({@see DocumentDiscount::forInvoice()}).
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('invoices', function (Blueprint $table) {
            $table->boolean('document_discount_reduces_tax')->default(false)->after('document_discount_pct');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('document_discount_reduces_tax');
        });
    }
};
