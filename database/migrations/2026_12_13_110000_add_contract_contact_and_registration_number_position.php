<?php

use App\Enums\RegistrationNumberPosition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two printed-document options:
 *
 * - `contract_contact` on estimates, sales orders and invoices: who at the
 *   customer the contract was signed with, printed next to the P.O. number and
 *   carried from an estimate to the documents converted from it, as
 *   `customer_po` is. `invoice_settings.show_contract_contact` shows the field
 *   on the invoice form, as `show_customer_po` does.
 * - `invoice_settings.tax_number_position`: whether the registration numbers
 *   (GST/HST, QST/PST, company number) print in the footer, as before, or
 *   under the document title ({@see RegistrationNumberPosition}).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('contract_contact', 100)->nullable()->after('customer_po');
        });

        Schema::table('estimates', function (Blueprint $table) {
            $table->string('contract_contact', 100)->nullable()->after('customer_po');
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->string('contract_contact', 100)->nullable()->after('customer_po');
        });

        Schema::table('invoice_settings', function (Blueprint $table) {
            $table->boolean('show_contract_contact')->default(false)->after('show_customer_po');
            $table->string('tax_number_position', 20)->default('footer')->after('show_tax_number');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_settings', function (Blueprint $table) {
            $table->dropColumn(['show_contract_contact', 'tax_number_position']);
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropColumn('contract_contact');
        });

        Schema::table('estimates', function (Blueprint $table) {
            $table->dropColumn('contract_contact');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('contract_contact');
        });
    }
};
