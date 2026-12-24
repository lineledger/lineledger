<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * A sales receipt is refunded with a credit memo that is paid back at once
 * (RefundSalesReceipt). This column ties that credit memo to the sales receipt
 * it gives back, so the receipt can report what has been refunded, refuse a
 * refund of more than it took in, and refuse to be voided or deleted while a
 * refund stands.
 *
 * A plain indexed id, no foreign key, like the refund links on cheques and
 * customer receipts: the deletion engine refuses the delete explicitly
 * (DocumentReferenceRegistry), and nothing cascades or is set to null.
 */
return new class extends Migration
{
    public function up(): void
    {
        RestartableSchema::table('credit_memos', function (Blueprint $table) {
            $table->unsignedBigInteger('sales_receipt_id')->nullable()->after('contact_id');
            $table->index(['company_id', 'sales_receipt_id']);
        });
    }

    public function down(): void
    {
        RestartableSchema::table('credit_memos', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'sales_receipt_id']);
            $table->dropColumn('sales_receipt_id');
        });
    }
};
