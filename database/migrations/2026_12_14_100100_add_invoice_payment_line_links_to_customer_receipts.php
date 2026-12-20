<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * A QuickBooks-style Payment line on an invoice (money taken at the time of
 * sale) is recorded as a customer payment applied to that invoice, so it reaches
 * Make Deposits, statements and payment history like any other payment. These
 * columns tie the payment to the invoice and the Payment item it came from; the
 * invoice owns it (InvoicePaymentLineSync keeps it in step, and deleting the
 * invoice deletes it).
 *
 * Plain indexed ids, no foreign keys, like the refund links beside them: the
 * deletion engine clears references explicitly.
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('customer_receipts', function (Blueprint $table) {
            $table->unsignedBigInteger('paid_on_invoice_id')->nullable()->after('from_invoice_id');
            $table->unsignedBigInteger('payment_item_id')->nullable()->after('paid_on_invoice_id');
            $table->index(['company_id', 'paid_on_invoice_id']);
        });
    }

    public function down(): void
    {
        RestartableSchema::table('customer_receipts', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'paid_on_invoice_id']);
            $table->dropColumn(['paid_on_invoice_id', 'payment_item_id']);
        });
    }
};
