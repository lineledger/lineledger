<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * QuickBooks Desktop's Subtotal, Discount and Payment item types.
 *
 * Items: a Discount item takes either a fixed amount (default_price_cents) or a
 * percentage (default_rate_pct); a Payment item names where the money goes
 * (deposit_account_id: Undeposited Funds or a bank) and how it was paid.
 *
 * Sales lines: each line records its type (copied from the item when saved, so a
 * posted document keeps its meaning if the item is later edited) and, for a
 * percentage discount, the rate. A Subtotal line has no account, so account_id
 * becomes nullable on the tables where it was required.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const LINE_TABLES = [
        'invoice_lines',
        'estimate_lines',
        'sales_order_lines',
        'sales_receipt_lines',
        'credit_memo_lines',
        'recurring_document_lines',
        'invoice_template_lines',
    ];

    /** @var list<string> tables whose account_id was NOT NULL */
    private const REQUIRED_ACCOUNT_TABLES = [
        'invoice_lines',
        'estimate_lines',
        'sales_order_lines',
        'sales_receipt_lines',
        'credit_memo_lines',
        'recurring_document_lines',
    ];

    public function up(): void
    {
        RestartableSchema::table('items', function (Blueprint $table) {
            $table->decimal('default_rate_pct', 9, 4)->nullable()->after('default_price_cents');
            $table->foreignId('deposit_account_id')->nullable()->after('cogs_account_id')->constrained('accounts')->nullOnDelete();
            $table->foreignId('payment_method_id')->nullable()->after('deposit_account_id')->constrained('payment_methods')->nullOnDelete();
        });

        foreach (self::LINE_TABLES as $name) {
            RestartableSchema::table($name, function (Blueprint $table) {
                $table->string('line_type', 20)->default('standard')->after('id');
                $table->decimal('rate_pct', 9, 4)->nullable()->after('unit_price_cents');
            });
        }

        foreach (self::REQUIRED_ACCOUNT_TABLES as $name) {
            RestartableSchema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('account_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        foreach (self::LINE_TABLES as $name) {
            RestartableSchema::table($name, function (Blueprint $table) {
                $table->dropColumn(['line_type', 'rate_pct']);
            });
        }

        RestartableSchema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_method_id');
            $table->dropConstrainedForeignId('deposit_account_id');
            $table->dropColumn('default_rate_pct');
        });
    }
};
