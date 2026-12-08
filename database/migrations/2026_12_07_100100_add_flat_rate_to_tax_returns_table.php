<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A VAT return under HMRC's Flat Rate Scheme.
 *
 * `outside_scheme_journal_line_ids` is the reviewer's ticks — the VAT account
 * lines accounted for outside the scheme (a sale of capital goods, a capital
 * purchase of £2,000 or more) — a twin of `excluded_journal_line_ids`.
 *
 * `flat_rate` is the scheme's calculation frozen at filing: each part of the
 * period with its rate, flat rate turnover and flat rate VAT, and the totals.
 * It is the record VAT Notice 733 §7.2 asks a business to keep. It holds no
 * row ids, and is null for a draft and for a return outside the scheme.
 *
 * `tax_return_lines.flat_rate_treatment` is how each snapshotted line was
 * treated when the return was filed — in the scheme, or outside it — and null
 * for a line dated on a day off the scheme. The void of a transaction follows
 * what a filed return did with the transaction itself, and this is where a
 * later return reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tax_returns', function (Blueprint $table) {
            $table->json('outside_scheme_journal_line_ids')->nullable()->after('excluded_journal_line_ids');
            $table->json('flat_rate')->nullable()->after('vat_boxes');
        });

        Schema::table('tax_return_lines', function (Blueprint $table) {
            $table->string('flat_rate_treatment', 32)->nullable()->after('is_reversal');
        });
    }

    public function down(): void
    {
        Schema::table('tax_return_lines', function (Blueprint $table) {
            $table->dropColumn('flat_rate_treatment');
        });

        Schema::table('tax_returns', function (Blueprint $table) {
            $table->dropColumn(['outside_scheme_journal_line_ids', 'flat_rate']);
        });
    }
};
