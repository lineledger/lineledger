<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\CreditMemoStatus;
use App\Enums\FundType;
use App\Enums\InvoiceStatus;
use App\Enums\ItemType;
use App\Enums\ReceiptStatus;
use App\Enums\SalesReceiptStatus;
use App\Enums\StockAdjustmentReason;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\SalesReceiptRefundedException;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Models\Fund;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\TaxCode;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\StockAdjustmentPoster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/*
 * RefundSalesReceipt: a sales receipt is refunded with a posted credit memo
 * for what is given back, paid back at once by a card refund (a negative
 * customer receipt). These tests read the ledger across the three entries
 * (the sale, the credit memo, the refund) to show what the books hold
 * afterwards.
 *
 * A journal row is [account code, debit, credit]; a ledger is each account's
 * posted debits less credits, by code, with accounts at zero left out. A
 * British Columbia organization: GST 5% and PST-BC 7%.
 *
 *   1100 Accounts Receivable   1200 Undeposited Funds   1000 Chequing
 *   2200 GST/HST Payable       2210 PST Payable
 *   4000 Sales                 4100 Services
 *   1400 Inventory Asset       5000 Cost of Goods Sold
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->sales = Account::query()->where('code', '4000')->firstOrFail();
    $this->services = Account::query()->where('code', '4100')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('code', '1000')->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();
    $this->customer = Contact::create(['display_name' => 'Online Shopper', 'is_customer' => true]);

    // A posted sales receipt dated 2026-05-20, into Undeposited Funds unless told otherwise.
    $this->sale = function (array $lines, array $header = []): SalesReceipt {
        $receipt = app(SaveSalesReceipt::class)->handle([
            'contact_id' => $this->customer->id,
            'receipt_date' => '2026-05-20',
            'deposit_to_account_id' => $this->uf->id,
            'lines' => $lines,
            ...$header,
        ]);
        app(SalesReceiptPoster::class)->post($receipt);

        return $receipt->fresh();
    };

    // 2 mugs at 24.00 plus GST: 48.00 + 2.40 = 50.40.
    $this->mugs = fn (array $header = []): SalesReceipt => ($this->sale)([
        ['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id],
    ], $header);

    $this->refund = fn (SalesReceipt $receipt, array $data = []): array => app(RefundSalesReceipt::class)->handle($receipt, ['refund_date' => '2026-05-25', ...$data]);

    $this->rows = fn (Model $document): array => JournalEntry::query()->findOrFail($document->fresh()->journal_entry_id)->lines()->with('account')->orderBy('line_order')->get()
        ->map(fn ($line): array => [$line->account->code, (int) $line->debit_cents, (int) $line->credit_cents])->all();

    $this->ledger = fn (): array => DB::table('journal_lines as l')
        ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
        ->join('accounts as a', 'a.id', '=', 'l.account_id')
        ->where('e.company_id', $this->company->id)->where('e.is_posted', true)
        ->groupBy('a.code')->orderBy('a.code')
        ->selectRaw('a.code, SUM(l.debit_cents) - SUM(l.credit_cents) AS net')
        ->pluck('net', 'a.code')->map(fn ($net): int => (int) $net)->filter()->all();

    // What the customer owes on the receivable account, from its posted lines.
    $this->receivable = fn (Contact $contact): int => (int) DB::table('journal_lines as l')
        ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
        ->join('accounts as a', 'a.id', '=', 'l.account_id')
        ->where('e.company_id', $this->company->id)->where('e.is_posted', true)
        ->where('a.subtype', AccountSubtype::AccountsReceivable->value)
        ->where('l.contact_id', $contact->id)
        ->selectRaw('COALESCE(SUM(l.debit_cents) - SUM(l.credit_cents), 0) AS net')
        ->value('net');

    $this->amounts = fn (Model $document): array => $document->fresh()->lines->map(fn ($line): array => [
        (int) $line->line_subtotal_cents, (int) $line->line_tax_cents, (int) $line->secondary_tax_cents, (int) $line->line_total_cents,
    ])->all();

    $this->sound = fn (): int => Artisan::call('integrity:check', ['company' => $this->company->id, '--no-alert' => true, '--no-log' => true]);

    $this->written = fn (): array => [CreditMemo::query()->count(), CustomerReceipt::query()->count(), JournalEntry::query()->count()];
});

afterEach(fn () => app()->forgetInstance('current_company'));

// ---- a whole refund ----------------------------------------------------------

it('refunds a whole sales receipt: a posted credit memo, paid back at once, and the three entries net to nothing', function () {
    $receipt = ($this->mugs)();

    expect(($this->ledger)())->toBe(['1200' => 5040, '2200' => -240, '4000' => -4800]);

    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($receipt);

    expect($creditMemo->status)->toBe(CreditMemoStatus::Posted)
        ->and($creditMemo->sales_receipt_id)->toBe($receipt->id)
        ->and($creditMemo->contact_id)->toBe($this->customer->id)
        ->and($creditMemo->credit_memo_date->toDateString())->toBe('2026-05-25')
        ->and($creditMemo->memo)->toBe("Refund of sales receipt {$receipt->sales_receipt_no}")
        ->and([(int) $creditMemo->subtotal_cents, (int) $creditMemo->tax_cents, (int) $creditMemo->total_cents])->toBe([4800, 240, 5040])
        ->and($refund->status)->toBe(ReceiptStatus::Posted)
        ->and($refund->credit_memo_id)->toBe($creditMemo->id)
        ->and($refund->contact_id)->toBe($this->customer->id)
        ->and((int) $refund->amount_cents)->toBe(-5040)
        ->and($refund->deposit_to_account_id)->toBe($this->uf->id)
        ->and($refund->receipt_date->toDateString())->toBe('2026-05-25')
        ->and($refund->memo)->toBe("Refund of sales receipt {$receipt->sales_receipt_no}");

    // The sale, the credit memo that mirrors it, and the money going back out.
    expect(($this->rows)($receipt))->toBe([['1200', 5040, 0], ['4000', 0, 4800], ['2200', 0, 240]])
        ->and(($this->rows)($creditMemo))->toBe([['4000', 4800, 0], ['2200', 240, 0], ['1100', 0, 5040]])
        ->and(($this->rows)($refund))->toBe([['1200', 0, 5040], ['1100', 5040, 0]]);

    // Income and tax are back where they started, the receivable is untouched
    // and the account the sale went into has paid out exactly what came in.
    expect(($this->ledger)())->toBe([])
        ->and(($this->receivable)($this->customer))->toBe(0)
        ->and((int) $this->customer->fresh()->ar_balance_cents)->toBe(0)
        ->and((int) $this->uf->fresh()->balance_cents)->toBe(0)
        ->and(($this->sound)())->toBe(0);

    // The receipt itself is unchanged, and knows it has been refunded.
    $receipt->refresh();

    expect($receipt->status)->toBe(SalesReceiptStatus::Posted)
        ->and((int) $receipt->total_cents)->toBe(5040)
        ->and($receipt->refundedCents())->toBe(5040)
        ->and((int) $receipt->total_cents - $receipt->refundedCents())->toBe(0)
        ->and($receipt->refundCreditMemos->pluck('id')->all())->toBe([$creditMemo->id])
        // The credit is spent: nothing is left on the credit memo to refund again.
        ->and($creditMemo->remainingRefundableCents())->toBe(0);
});

it('gives back a tax-inclusive sale with stated taxes and amount discounts to the cent', function () {
    // An online order priced tax-inclusive, as the shop charged it:
    //   3 shirts at 19.99 gross, 5.00 off as a coupon, GST 2.34 and PST 3.21 stated
    //   shipping 9.95 gross, GST worked out of it
    //   a 2.50 gift card taken off as its own line, untaxed
    $receipt = ($this->sale)([
        [
            'description' => 'T-shirt', 'quantity' => '3', 'unit_price_cents' => 1999, 'account_id' => $this->sales->id,
            'line_discount_cents' => 500,
            'tax_code_id' => $this->gst->id, 'tax_override_cents' => 234,
            'secondary_tax_code_id' => $this->pst->id, 'secondary_tax_override_cents' => 321,
        ],
        ['description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 995, 'account_id' => $this->services->id, 'tax_code_id' => $this->gst->id],
        ['description' => 'Gift card', 'quantity' => '1', 'unit_price_cents' => -250, 'account_id' => $this->sales->id],
    ], ['prices_include_tax' => true]);

    // 59.97 - 5.00 = 54.97 gross, less 2.34 and 3.21; 9.95 = 9.48 + 0.47; -2.50.
    expect(($this->amounts)($receipt))->toBe([[4942, 234, 321, 5497], [948, 47, 0, 995], [-250, 0, 0, -250]])
        ->and((int) $receipt->total_cents)->toBe(6242);

    $before = ($this->ledger)();

    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($receipt);

    expect($creditMemo->prices_include_tax)->toBeTrue()
        ->and(($this->amounts)($creditMemo))->toBe(($this->amounts)($receipt))
        ->and([(int) $creditMemo->subtotal_cents, (int) $creditMemo->tax_cents, (int) $creditMemo->total_cents])
        ->toBe([(int) $receipt->subtotal_cents, (int) $receipt->tax_cents, 6242])
        ->and((int) $refund->amount_cents)->toBe(-6242)
        // The stated taxes and the amount discount came across as they were.
        ->and($creditMemo->lines[0]->tax_override_cents)->toBe(234)
        ->and($creditMemo->lines[0]->secondary_tax_override_cents)->toBe(321)
        ->and((int) $creditMemo->lines[0]->line_discount_cents)->toBe(500)
        ->and($creditMemo->lines[1]->tax_override_cents)->toBeNull();

    expect($before)->toBe(['1200' => 6242, '2200' => -281, '2210' => -321, '4000' => -4692, '4100' => -948])
        ->and(($this->rows)($creditMemo))->toBe([['4000', 4692, 0], ['4100', 948, 0], ['2200', 281, 0], ['2210', 321, 0], ['1100', 0, 6242]])
        ->and(($this->rows)($refund))->toBe([['1200', 0, 6242], ['1100', 6242, 0]])
        ->and(($this->ledger)())->toBe([])
        ->and(($this->receivable)($this->customer))->toBe(0)
        ->and(($this->sound)())->toBe(0);
});

it('gives back a sale whose tax was stated on top of the price, to the cent', function () {
    // 3 at 3.33 is 9.99; 5% works out to 0.50, but the shop charged 0.49.
    $receipt = ($this->sale)([
        ['description' => 'Sticker', 'quantity' => '3', 'unit_price_cents' => 333, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 49],
        ['description' => 'Poster', 'quantity' => '1', 'unit_price_cents' => 1500, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id],
    ]);

    expect((int) $receipt->total_cents)->toBe(999 + 49 + 1500 + 75 + 105);

    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($receipt);

    expect(($this->amounts)($creditMemo))->toBe([[999, 49, 0, 1048], [1500, 75, 105, 1680]])
        ->and((int) $creditMemo->total_cents)->toBe((int) $receipt->total_cents)
        ->and((int) $refund->amount_cents)->toBe(-(int) $receipt->total_cents)
        ->and(($this->ledger)())->toBe([])
        ->and(($this->sound)())->toBe(0);
});

it('still gives back exactly what was charged when a tax code\'s rate has changed since the sale', function () {
    $receipt = ($this->mugs)();

    // GST goes from 5% to 6% after the sale. A copy worked out today would
    // come to 50.88, not the 50.40 the customer paid.
    $this->gst->update(['rate_basis_points' => 600]);

    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($receipt);

    expect(($this->amounts)($creditMemo))->toBe([[4800, 240, 0, 5040]])
        // The tax is stated as the sale charged it, so a later repost keeps it.
        ->and($creditMemo->lines[0]->tax_override_cents)->toBe(240)
        ->and((int) $refund->amount_cents)->toBe(-5040)
        ->and(($this->ledger)())->toBe([]);
});

it('refuses a whole refund it can no longer copy line for line, and takes the lines instead', function () {
    $item = Item::factory()->create(['name' => 'Gift wrap', 'income_account_id' => $this->sales->id, 'default_price_cents' => 500]);
    $receipt = ($this->sale)([
        ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->sales->id],
        ['item_id' => $item->id, 'description' => 'Gift wrap', 'quantity' => '1', 'unit_price_cents' => 500, 'account_id' => $this->sales->id],
    ]);

    // The item has been made a Subtotal since: copied today, its line would come to nothing.
    $item->update(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    $written = ($this->written)();

    expect(fn () => ($this->refund)($receipt))
        ->toThrow(ValidationException::class, 'This sales receipt can no longer be refunded whole: an item or tax code on it has changed since the sale, so its lines can\'t be copied as they were. Send the lines to refund instead, through the API.')
        ->and(($this->written)())->toBe($written);

    ['credit_memo' => $creditMemo] = ($this->refund)($receipt, ['lines' => [['description' => 'Teapot and gift wrap', 'quantity' => '1', 'unit_price_cents' => 8500, 'account_id' => $this->sales->id]]]);

    expect((int) $creditMemo->total_cents)->toBe(8500)
        ->and(($this->ledger)())->toBe([]);
});

it('leaves the customer\'s open invoices alone', function () {
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id, 'invoice_date' => '2026-05-01',
        'lines' => [['description' => 'Catering', 'quantity' => '1', 'unit_price_cents' => 30000, 'account_id' => $this->sales->id]],
    ]);
    app(InvoicePoster::class)->post($invoice);

    ($this->refund)(($this->mugs)());

    // The credit was paid back, so none of it settles what the customer still owes.
    expect($invoice->fresh()->balanceCents())->toBe(30000)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Posted)
        ->and(($this->receivable)($this->customer))->toBe(30000)
        ->and((int) $this->customer->fresh()->ar_balance_cents)->toBe(30000)
        ->and(($this->sound)())->toBe(0);
});

it('carries a line\'s item, date, discount, class, location and fund, and subtotal and discount lines, onto the credit memo', function () {
    $class = Classification::create(['name' => 'Online store']);
    $location = Location::create(['name' => 'Warehouse']);
    $fund = Fund::create(['name' => 'Building Fund', 'fund_type' => FundType::Restricted, 'is_default' => false, 'is_active' => true]);
    $mug = Item::factory()->create(['name' => 'Mug', 'income_account_id' => $this->sales->id, 'default_price_cents' => 2400]);
    $subtotal = Item::factory()->create(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    $promo = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->sales->id, 'default_rate_pct' => '50']);

    $receipt = ($this->sale)([
        [
            'item_id' => $mug->id, 'description' => 'Ceramic mug', 'service_date' => '2026-05-19', 'quantity' => '2', 'unit_price_cents' => 2400,
            'line_discount_pct' => '10', 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id,
            'class_id' => $class->id, 'location_id' => $location->id, 'fund_id' => $fund->id,
        ],
        ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->sales->id],
        ['item_id' => $subtotal->id],
        // 5% off the subtotal above: its own percentage, not the item's default 50%.
        ['item_id' => $promo->id, 'rate_pct' => '5'],
        ['item_id' => $promo->id, 'unit_price_cents' => 250, 'rate_pct' => null],
    ]);

    ['credit_memo' => $creditMemo] = ($this->refund)($receipt);

    $kept = ['line_type', 'item_id', 'account_id', 'description', 'quantity', 'unit_price_cents', 'rate_pct', 'line_discount_pct', 'line_discount_cents', 'tax_code_id', 'secondary_tax_code_id', 'class_id', 'location_id', 'fund_id', 'line_subtotal_cents', 'line_tax_cents', 'line_total_cents'];
    $shape = fn (Model $document): array => $document->fresh()->lines->map(fn ($line): array => [
        ...collect($line->only($kept))->map(fn ($value) => $value instanceof BackedEnum ? $value->value : $value)->all(),
        'service_date' => $line->service_date?->toDateString(),
    ])->all();

    expect($shape($creditMemo))->toBe($shape($receipt))
        ->and($creditMemo->lines[0]->fund_id)->toBe($fund->id)
        ->and($creditMemo->lines[0]->service_date->toDateString())->toBe('2026-05-19')
        ->and($creditMemo->lines[3]->rate_pct)->toBe('5.0000')
        ->and((int) $creditMemo->total_cents)->toBe((int) $receipt->total_cents)
        ->and(($this->ledger)())->toBe([]);

    // The class and location reach the credit memo's entry as they reached the sale's.
    $tagged = JournalEntry::query()->findOrFail($creditMemo->journal_entry_id)->lines->firstWhere('class_id', $class->id);

    expect((int) $tagged->debit_cents)->toBe(4320)
        ->and($tagged->location_id)->toBe($location->id);
});

it('refuses a second whole refund, and writes nothing', function () {
    $receipt = ($this->mugs)();
    ($this->refund)($receipt);
    $written = ($this->written)();

    expect(fn () => ($this->refund)($receipt->fresh()))
        ->toThrow(ValidationException::class, 'This sales receipt has already been refunded in full.');

    expect(($this->written)())->toBe($written)
        ->and(($this->ledger)())->toBe([]);
});

// ---- part of a sale ----------------------------------------------------------

it('refunds part of a sale by the lines it is sent, and no more than the sale has left', function () {
    $receipt = ($this->sale)([
        ['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id],
        ['description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 1200, 'account_id' => $this->services->id, 'tax_code_id' => $this->gst->id],
    ]);

    expect((int) $receipt->total_cents)->toBe(6300);

    // One mug comes back: 24.00 + 1.20.
    $oneMug = [['description' => 'Ceramic mug', 'quantity' => '1', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]];

    ['credit_memo' => $first, 'receipt' => $firstRefund] = ($this->refund)($receipt, ['lines' => $oneMug]);

    expect((int) $first->total_cents)->toBe(2520)
        ->and((int) $firstRefund->amount_cents)->toBe(-2520)
        ->and($receipt->fresh()->refundedCents())->toBe(2520)
        ->and($receipt->total_cents - $receipt->fresh()->refundedCents())->toBe(3780)
        // Income and tax are down by the part refunded; the rest of the sale stands.
        ->and(($this->ledger)())->toBe(['1200' => 3780, '2200' => -180, '4000' => -2400, '4100' => -1200])
        ->and(($this->receivable)($this->customer))->toBe(0);

    // A whole refund is no longer on offer.
    expect(fn () => ($this->refund)($receipt->fresh()))
        ->toThrow(ValidationException::class, '25.20 of this sales receipt has already been refunded, so it can\'t be refunded whole. Send the lines to refund, up to the 37.80 that is left.');

    // Nor is more than is left: 2 mugs again would be 50.40 against 37.80.
    $written = ($this->written)();

    try {
        ($this->refund)($receipt->fresh(), ['lines' => [['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]]]);
        $this->fail('An over-refund was accepted.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['lines' => ["These lines come to 50.40, but only 37.80 of sales receipt {$receipt->sales_receipt_no} is left to refund."]]);
    }

    expect(($this->written)())->toBe($written);

    // The rest, in the receipt's own terms: the other mug and the shipping.
    ['credit_memo' => $second] = ($this->refund)($receipt->fresh(), ['lines' => [
        ...$oneMug,
        ['description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 1200, 'account_id' => $this->services->id, 'tax_code_id' => $this->gst->id],
    ]]);

    expect((int) $second->total_cents)->toBe(3780)
        ->and($receipt->fresh()->refundedCents())->toBe(6300)
        ->and($receipt->fresh()->refundCreditMemos->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and(($this->ledger)())->toBe([])
        ->and(($this->receivable)($this->customer))->toBe(0)
        ->and(($this->sound)())->toBe(0);
});

it('prices the lines of a part refund as the receipt prices its own', function () {
    // Prices include tax on the sale, so they do on its refund: 24.00 is the
    // whole of what comes back for one mug, 22.86 of it income and 1.14 GST.
    $receipt = ($this->mugs)(['prices_include_tax' => true]);

    expect((int) $receipt->total_cents)->toBe(4800);

    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($receipt, ['lines' => [
        ['description' => 'Ceramic mug', 'quantity' => '1', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id],
    ]]);

    expect($creditMemo->prices_include_tax)->toBeTrue()
        ->and(($this->amounts)($creditMemo))->toBe([[2286, 114, 0, 2400]])
        ->and((int) $refund->amount_cents)->toBe(-2400)
        ->and(($this->ledger)())->toBe(['1200' => 2400, '2200' => -115, '4000' => -2285]);
});

it('refuses lines that come to nothing, or none at all', function () {
    $receipt = ($this->mugs)();

    expect(fn () => ($this->refund)($receipt, ['lines' => []]))
        ->toThrow(ValidationException::class, 'Send at least one line to refund, or leave the lines out to refund the whole sales receipt.')
        // A caller whose lines went missing must not give the whole sale back.
        ->and(fn () => ($this->refund)($receipt, ['lines' => null]))
        ->toThrow(ValidationException::class, 'Send at least one line to refund, or leave the lines out to refund the whole sales receipt.')
        ->and(fn () => ($this->refund)($receipt, ['lines' => [['description' => 'Nothing', 'quantity' => '1', 'unit_price_cents' => 0, 'account_id' => $this->sales->id]]]))
        ->toThrow(ValidationException::class, 'The lines to refund must come to more than zero.');

    expect(CreditMemo::query()->count())->toBe(0);
});

// ---- who and where -----------------------------------------------------------

it('needs a customer for a sale that has none, and keeps to the customer of one that has', function () {
    $walkIn = ($this->mugs)(['contact_id' => null]);
    $other = Contact::create(['display_name' => 'Someone Else', 'is_customer' => true]);
    $vendor = Contact::create(['display_name' => 'A Supplier', 'is_vendor' => true]);

    $refused = function (SalesReceipt $receipt, array $data): array {
        try {
            ($this->refund)($receipt, $data);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return [];
    };

    expect($refused($walkIn, []))->toBe(['contact_id' => ['This sales receipt has no customer, and its refund is recorded as a credit memo, which needs one. Choose the customer the money goes back to.']])
        ->and($refused($walkIn, ['contact_id' => $vendor->id]))->toBe(['contact_id' => ['Choose a customer for the refund.']])
        ->and(CreditMemo::query()->count())->toBe(0);

    // Named, the refund is that customer's; the sale itself stays without one.
    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($walkIn, ['contact_id' => $other->id]);

    expect($creditMemo->contact_id)->toBe($other->id)
        ->and($refund->contact_id)->toBe($other->id)
        ->and($walkIn->fresh()->contact_id)->toBeNull()
        ->and(($this->receivable)($other))->toBe(0)
        ->and(($this->ledger)())->toBe([]);

    // A sale with a customer is refunded to that customer and no other.
    $theirs = ($this->mugs)();

    expect($refused($theirs, ['contact_id' => $other->id]))->toBe(['contact_id' => ['The refund goes to the customer on the sales receipt. Leave the customer out, or send that one.']]);

    ['credit_memo' => $same] = ($this->refund)($theirs, ['contact_id' => $this->customer->id]);

    expect($same->contact_id)->toBe($this->customer->id);
});

it('pays the refund out of the account the sale went into unless another is named, by the same method', function () {
    $method = PaymentMethod::query()->orderBy('id')->firstOrFail();
    $otherMethod = PaymentMethod::query()->orderByDesc('id')->firstOrFail();

    // Into the bank by card: the refund leaves the bank, by card.
    $banked = ($this->mugs)(['deposit_to_account_id' => $this->bank->id, 'payment_method_id' => $method->id]);
    ['receipt' => $back] = ($this->refund)($banked, ['reference' => 're_3QXk2e', 'credit_memo_no' => 'CM-WEB-7', 'receipt_no' => 'RF-WEB-7', 'memo' => 'Order #7 returned']);

    expect($back->deposit_to_account_id)->toBe($this->bank->id)
        ->and($back->payment_method_id)->toBe($method->id)
        ->and($back->reference)->toBe('re_3QXk2e')
        ->and($back->receipt_no)->toBe('RF-WEB-7')
        ->and($back->memo)->toBe('Order #7 returned')
        ->and($back->creditMemo->credit_memo_no)->toBe('CM-WEB-7')
        ->and($back->creditMemo->memo)->toBe('Order #7 returned')
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(0);

    // Into Undeposited Funds, refunded from the bank instead, by another method.
    $parked = ($this->mugs)();
    ['receipt' => $fromBank] = ($this->refund)($parked, ['deposit_to_account_id' => $this->bank->id, 'payment_method_id' => $otherMethod->id]);

    expect($fromBank->deposit_to_account_id)->toBe($this->bank->id)
        ->and($fromBank->payment_method_id)->toBe($otherMethod->id)
        ->and(($this->ledger)())->toBe(['1000' => -5040, '1200' => 5040]);

    // Not an account money can be paid from.
    expect(fn () => ($this->refund)(($this->mugs)(), ['deposit_to_account_id' => $this->sales->id]))
        ->toThrow(ValidationException::class, 'Select an account to refund from.');
});

it('refuses a refund dated before the sale, of a draft, of a voided sale, or in a closed period', function () {
    $receipt = ($this->mugs)();

    expect(fn () => ($this->refund)($receipt, ['refund_date' => '2026-05-19']))
        ->toThrow(ValidationException::class, 'A refund can\'t be dated before the sale it refunds (2026-05-20).')
        ->and(fn () => ($this->refund)($receipt, ['refund_date' => '']))
        ->toThrow(ValidationException::class, 'Enter the refund date.');

    $draft = app(SaveSalesReceipt::class)->handle([
        'receipt_date' => '2026-05-20', 'deposit_to_account_id' => $this->uf->id,
        'lines' => [['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id]],
    ]);

    expect(fn () => ($this->refund)($draft))->toThrow(PostingValidationException::class, 'Only a posted sales receipt can be refunded.');

    $voided = ($this->mugs)();
    app(SalesReceiptPoster::class)->void($voided);

    expect(fn () => ($this->refund)($voided->fresh()))->toThrow(PostingValidationException::class, 'Only a posted sales receipt can be refunded.');

    // The books are closed through the refund date: nothing is written, not
    // even the credit memo the refund would have started with.
    $written = ($this->written)();
    $this->company->update(['lock_date' => '2026-05-31']);

    expect(fn () => ($this->refund)($receipt->fresh()))->toThrow(PeriodLockedException::class)
        ->and(($this->written)())->toBe($written)
        ->and($receipt->fresh()->refundedCents())->toBe(0);
});

it('refuses to refund a foreign-currency sale, which the card refund can\'t pay back yet', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    ExchangeRate::create(['company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD', 'rate' => '1.40', 'rate_date' => '2026-05-20', 'source' => ExchangeRate::SOURCE_API]);

    $receipt = ($this->mugs)(['currency_code' => 'USD', 'deposit_to_account_id' => $this->bank->id]);
    $written = ($this->written)();
    $ledger = ($this->ledger)();

    expect($receipt->currency_code)->toBe('USD')
        ->and(fn () => ($this->refund)($receipt))->toThrow(PostingValidationException::class, 'Refunding a foreign-currency sales receipt isn\'t supported yet.')
        ->and(($this->written)())->toBe($written)
        ->and(($this->ledger)())->toBe($ledger);

    // A customer in a foreign currency, sold to in the home currency, is
    // refunded in the home currency: the credit memo follows the sale.
    $american = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $home = ($this->mugs)(['contact_id' => $american->id, 'currency_code' => 'CAD']);

    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($home);

    expect($home->currency_code)->toBeNull()
        ->and($creditMemo->currency_code)->toBeNull()
        ->and($refund->currency_code)->toBeNull()
        ->and(($this->rows)($creditMemo))->toBe([['4000', 4800, 0], ['2200', 240, 0], ['1100', 0, 5040]])
        ->and(($this->receivable)($american))->toBe(0);
});

// ---- what a refund protects ----------------------------------------------------

it('keeps a refunded sale from being voided, deleted or shrunk, and frees it once the refund is undone', function () {
    $receipt = ($this->sale)([
        ['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id],
        ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->sales->id],
    ]);

    // The teapot goes back: 80.00 of the 128.00.
    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($receipt, ['lines' => [
        ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->sales->id],
    ]]);

    $edit = fn (int $mugCents): SalesReceipt => app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->customer->id, 'receipt_date' => '2026-05-20', 'deposit_to_account_id' => $this->uf->id,
        'lines' => [['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => $mugCents, 'account_id' => $this->sales->id]],
    ], $receipt->fresh());

    // Void: refused, naming the credit memo.
    expect(fn () => app(SalesReceiptPoster::class)->void($receipt->fresh()))
        ->toThrow(SalesReceiptRefundedException::class, "This sales receipt has been refunded by credit memo {$creditMemo->credit_memo_no}. Void that credit memo and its refund first, then void the sales receipt.");

    // An edit down to 48.00, below the 80.00 refunded: refused, and nothing of it is kept.
    expect(fn () => $edit(2400))
        ->toThrow(SalesReceiptRefundedException::class, "80.00 of this sales receipt has been refunded (credit memo {$creditMemo->credit_memo_no}), so its total can't go below that. Void that credit memo and its refund first if the sale needs to be smaller.");

    expect((int) $receipt->fresh()->total_cents)->toBe(12800)
        ->and($receipt->fresh()->lines)->toHaveCount(2);

    // Delete: refused, with the credit memo to deal with first.
    try {
        app(TransactionDeleter::class)->delete($receipt->fresh());
        $this->fail('A refunded sales receipt was deleted.');
    } catch (DeletionBlockedException $e) {
        expect($e->blockers)->toHaveCount(1)
            ->and($e->blockers[0]->message)->toBe("Credit memo {$creditMemo->credit_memo_no} refunds this sales receipt. Delete its refund and then the credit memo first.")
            ->and($e->blockers[0]->url)->toBe(route('credit-memos.show', ['company' => $this->company->slug, 'credit_memo' => $creditMemo->id]));
    }

    // An edit that still covers the refund is fine: 2 mugs at 45.00 is 90.00.
    $edited = $edit(4500);
    app(SalesReceiptPoster::class)->repost($edited);

    expect((int) $receipt->fresh()->total_cents)->toBe(9000)
        ->and($receipt->fresh()->total_cents - $receipt->fresh()->refundedCents())->toBe(1000);

    // Undo the refund: its receipt first, then its credit memo.
    app(ReceiptPoster::class)->void($refund->fresh());

    // The credit memo still stands (the customer now holds the credit), so the sale is still held.
    expect($receipt->fresh()->refundedCents())->toBe(8000)
        ->and(fn () => app(SalesReceiptPoster::class)->void($receipt->fresh()))->toThrow(SalesReceiptRefundedException::class);

    app(CreditMemoPoster::class)->void($creditMemo->fresh());

    expect($receipt->fresh()->refundedCents())->toBe(0)
        ->and($receipt->fresh()->refundCreditMemos)->toHaveCount(0)
        ->and(($this->ledger)())->toBe(['1200' => 9000, '4000' => -9000]);

    // Free again: it can shrink, and be voided.
    app(SalesReceiptPoster::class)->repost($edit(2400));

    expect((int) $receipt->fresh()->total_cents)->toBe(4800);

    // A voided credit memo still names the receipt, so a delete waits for it to go too.
    expect(fn () => app(TransactionDeleter::class)->delete($receipt->fresh()))->toThrow(DeletionBlockedException::class);

    app(TransactionDeleter::class)->delete($refund->fresh());
    app(TransactionDeleter::class)->delete($creditMemo->fresh());
    app(SalesReceiptPoster::class)->void($receipt->fresh());

    expect($receipt->fresh()->status)->toBe(SalesReceiptStatus::Void)
        ->and(($this->ledger)())->toBe([]);

    app(TransactionDeleter::class)->delete($receipt->fresh());

    expect(SalesReceipt::query()->whereKey($receipt->id)->exists())->toBeFalse()
        ->and(($this->sound)())->toBe(0);
});

it('keeps the credit memo of a refund within the sale it gives back', function () {
    $receipt = ($this->sale)([
        ['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id],
        ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->sales->id],
    ]);

    ['credit_memo' => $mug] = ($this->refund)($receipt, ['lines' => [['description' => 'Ceramic mug', 'quantity' => '1', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id]]]);
    ['credit_memo' => $teapot] = ($this->refund)($receipt->fresh(), ['lines' => [['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->sales->id]]]);

    $edit = fn (CreditMemo $memo, int $cents): CreditMemo => app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id, 'credit_memo_date' => '2026-05-25',
        'lines' => [['description' => 'Ceramic mug', 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->sales->id]],
    ], $memo->fresh());

    // 128.00 sold, 80.00 of it refunded by the other credit memo: this one can be 48.00 at most.
    expect(fn () => $edit($mug, 4801))
        ->toThrow(SalesReceiptRefundedException::class, "This credit memo refunds sales receipt {$receipt->sales_receipt_no}, and 48.00 of that sale is left to refund, so its total can't be more than that.");

    expect((int) $mug->fresh()->total_cents)->toBe(2400);

    $raised = $edit($mug, 4800);
    app(CreditMemoPoster::class)->repost($raised);

    // The link survives the edit, and the sale now shows the larger credit.
    expect($raised->fresh()->sales_receipt_id)->toBe($receipt->id)
        ->and($receipt->fresh()->refundedCents())->toBe(12800)
        ->and($teapot->fresh()->sales_receipt_id)->toBe($receipt->id);

    // A credit memo that refunds no sales receipt is under no such limit.
    $plain = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id, 'credit_memo_date' => '2026-05-25',
        'lines' => [['description' => 'Goodwill', 'quantity' => '1', 'unit_price_cents' => 1_000_000, 'account_id' => $this->sales->id]],
    ]);

    expect($plain->sales_receipt_id)->toBeNull()
        ->and((int) $plain->total_cents)->toBe(1_000_000);
});

it('gives back no more tax than the sale charged', function () {
    $untaxed = ($this->sale)([['description' => 'Gift card', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->sales->id]]);
    $taxOnly = [['description' => 'Oops', 'quantity' => '1', 'unit_price_cents' => 1, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 9999]];
    $before = ($this->ledger)();

    expect(fn () => ($this->refund)($untaxed, ['lines' => $taxOnly]))
        ->toThrow(ValidationException::class, 'This sale charged 0.00 in tax, and its refunds would give back 99.99 of tax.')
        ->and(CreditMemo::query()->count())->toBe(0)
        ->and(($this->ledger)())->toBe($before);

    // 48.00 + 2.40: one mug with its 1.20, then the rest may not carry 1.30.
    $mugs = ($this->mugs)();
    $mug = fn (int $tax, int $price = 2400): array => ['lines' => [['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => $price, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => $tax]]];
    ($this->refund)($mugs, $mug(120));

    expect(fn () => ($this->refund)($mugs->fresh(), $mug(130, 2300)))->toThrow(ValidationException::class, 'would give back 2.50 of tax')
        ->and(($this->refund)($mugs->fresh(), $mug(120))['credit_memo']->tax_cents)->toBe(120)
        ->and($mugs->fresh()->refundedCents())->toBe(5040);

    // Nor can a refund's credit memo be edited up to it.
    $memo = CreditMemo::query()->where('sales_receipt_id', $mugs->id)->orderByDesc('id')->firstOrFail();
    expect(fn () => app(SaveCreditMemo::class)->handle(['contact_id' => $this->customer->id, 'credit_memo_date' => '2026-05-25', ...$mug(1200, 1320)], $memo))
        ->toThrow(ValidationException::class, 'would give back 13.20 of tax');
});

it('lets a sale refunded a unit at a time round its tax on each', function () {
    // 10 at 0.10 plus GST: 1.00 + 0.05. One alone carries a cent of tax (0.005 rounded up).
    $sale = ($this->sale)([['description' => 'Sticker', 'quantity' => '10', 'unit_price_cents' => 10, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]]);
    expect($sale->tax_cents)->toBe(5);

    foreach (range(1, 9) as $n) {
        ($this->refund)($sale->fresh(), ['lines' => [['description' => "Sticker {$n}", 'quantity' => '1', 'unit_price_cents' => 10, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]]]);
    }

    expect($sale->fresh()->refundedCents())->toBe(99);
});

it('keeps a refunded sale with its customer, and with the tax its refund gave back', function () {
    $sale = ($this->mugs)();
    ($this->refund)($sale);
    $other = Contact::create(['display_name' => 'Somebody Else', 'is_customer' => true]);
    $edit = fn (array $changes, ?SalesReceipt $edited = null): SalesReceipt => app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]],
        ...$changes,
    ], ($edited ?? $sale)->fresh());

    expect(fn () => $edit(['contact_id' => $other->id]))->toThrow(ValidationException::class, 'refunds this sales receipt to another customer')
        ->and(fn () => $edit(['contact_id' => null]))->toThrow(ValidationException::class, 'refunds this sales receipt to another customer')
        ->and(fn () => $edit(['lines' => [['description' => 'Untaxed', 'quantity' => '1', 'unit_price_cents' => 5040, 'account_id' => $this->sales->id]]]))
        ->toThrow(ValidationException::class, 'This sale would charge 0.00 in tax, but 2.40 of tax has been refunded on it.')
        ->and($sale->fresh())->contact_id->toBe($this->customer->id)->tax_cents->toBe(240)
        ->and($edit(['memo' => 'Order 1042'])->memo)->toBe('Order 1042');

    // A guest's sale takes the customer its refund was made out to, and no other.
    $guest = ($this->mugs)(['contact_id' => null]);
    ($this->refund)($guest, ['contact_id' => $other->id]);
    expect(fn () => $edit([], $guest))->toThrow(ValidationException::class, 'refunds this sales receipt to another customer')
        ->and($edit(['contact_id' => $other->id], $guest)->contact_id)->toBe($other->id);
});

it('keeps a refund dated on or after its sale, whichever of them is redated', function () {
    $receipt = ($this->mugs)();
    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($receipt);

    $lines = [['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 2400, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]];
    $dateMemo = function (string $date) use ($creditMemo, $lines): void {
        app(CreditMemoPoster::class)->repost(app(SaveCreditMemo::class)->handle(['contact_id' => $this->customer->id, 'credit_memo_date' => $date, 'lines' => $lines], $creditMemo->fresh()));
    };
    $dateSale = function (string $date) use ($receipt, $lines): void {
        app(SalesReceiptPoster::class)->repost(app(SaveSalesReceipt::class)->handle(['contact_id' => $this->customer->id, 'receipt_date' => $date, 'deposit_to_account_id' => $this->uf->id, 'lines' => $lines], $receipt->fresh()));
    };

    // The sale is dated 2026-05-20 and its refund 2026-05-25.
    expect(fn () => $dateMemo('2026-05-19'))
        ->toThrow(ValidationException::class, "This credit memo refunds sales receipt {$receipt->sales_receipt_no}, dated 2026-05-20, so it can't be dated before that.")
        ->and(fn () => $dateSale('2026-05-26'))
        ->toThrow(ValidationException::class, "Credit memo {$creditMemo->credit_memo_no}, dated 2026-05-25, refunds this sales receipt, so the sale can't be dated after that.")
        ->and($creditMemo->fresh()->credit_memo_date->toDateString())->toBe('2026-05-25')
        ->and($receipt->fresh()->receipt_date->toDateString())->toBe('2026-05-20');

    // The same day is fine, from either side.
    $dateMemo('2026-05-20');
    expect($creditMemo->fresh()->credit_memo_date->toDateString())->toBe('2026-05-20');

    // With the credit memo moved on, the card refund still holds the sale.
    $dateMemo('2026-06-30');

    expect(fn () => $dateSale('2026-05-26'))
        ->toThrow(ValidationException::class, "Refund {$refund->receipt_no}, dated 2026-05-25, pays this sales receipt back, so the sale can't be dated after that.");

    $dateSale('2026-05-25');

    // The poster holds the line for a caller that skips the Action.
    $receipt->fresh()->forceFill(['receipt_date' => '2026-07-01'])->save();
    expect(fn () => app(SalesReceiptPoster::class)->repost($receipt->fresh()))->toThrow(ValidationException::class);
    $receipt->fresh()->forceFill(['receipt_date' => '2026-05-25'])->save();

    // Once the refund is undone, nothing ties the two dates together.
    app(ReceiptPoster::class)->void($refund->fresh());
    app(CreditMemoPoster::class)->void($creditMemo->fresh());
    $dateSale('2026-07-01');

    expect($receipt->fresh()->receipt_date->toDateString())->toBe('2026-07-01')
        ->and(($this->sound)())->toBe(0);
});

it('moves the sales receipt\'s version whenever one of its refunds is made, voided or deleted', function () {
    $receipt = ($this->mugs)();
    $version = fn (): int => (int) $receipt->fresh()->row_version;
    $stamp = fn (): string => (string) DB::table('sales_receipts')->where('id', $receipt->id)->value('updated_at');

    $this->travelTo('2026-05-25 10:00:00');
    $before = [$version(), $stamp()];

    ['credit_memo' => $creditMemo, 'receipt' => $refund] = ($this->refund)($receipt);
    $made = [$version(), $stamp()];

    expect($made[0])->toBeGreaterThan($before[0])
        ->and($made[1])->toBe('2026-05-25 10:00:00');

    $this->travelTo('2026-05-26 10:00:00');
    app(ReceiptPoster::class)->void($refund->fresh());
    $refundVoided = [$version(), $stamp()];

    expect($refundVoided[0])->toBeGreaterThan($made[0])
        ->and($refundVoided[1])->toBe('2026-05-26 10:00:00');

    $this->travelTo('2026-05-27 10:00:00');
    app(CreditMemoPoster::class)->void($creditMemo->fresh());
    $memoVoided = [$version(), $stamp()];

    expect($memoVoided[0])->toBeGreaterThan($refundVoided[0])
        ->and($memoVoided[1])->toBe('2026-05-27 10:00:00');

    $this->travelTo('2026-05-28 10:00:00');
    app(TransactionDeleter::class)->delete($refund->fresh());
    app(TransactionDeleter::class)->delete($creditMemo->fresh());

    expect($version())->toBeGreaterThan($memoVoided[0])
        ->and($stamp())->toBe('2026-05-28 10:00:00');

    // A credit memo that refunds no sales receipt moves nothing.
    $settled = $version();
    $plain = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id, 'credit_memo_date' => '2026-05-25',
        'lines' => [['description' => 'Goodwill', 'quantity' => '1', 'unit_price_cents' => 1000, 'account_id' => $this->sales->id]],
    ]);
    app(CreditMemoPoster::class)->post($plain);

    expect($version())->toBe($settled);
});

// ---- stock and deposits --------------------------------------------------------

it('leaves stock where a credit memo leaves it, and a stock adjustment brings the goods back', function () {
    $inventory = Account::query()->where('subtype', AccountSubtype::Inventory->value)->firstOrFail();
    $cogs = Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail();
    $widget = Item::factory()->tracked()->create([
        'income_account_id' => $this->sales->id,
        'inventory_asset_account_id' => $inventory->id,
        'cogs_account_id' => $cogs->id,
        'default_price_cents' => 1000,
    ]);

    // 100 on hand at 5.00 each.
    $opening = StockAdjustment::create(['adjustment_no' => 'ADJ-OPEN', 'adjustment_date' => '2026-05-01', 'reason' => StockAdjustmentReason::OpeningBalance]);
    $opening->lines()->create(['item_id' => $widget->id, 'qty_change' => '100', 'unit_cost_cents' => 500, 'line_order' => 0]);
    app(StockAdjustmentPoster::class)->post($opening->fresh('lines.item'));

    $onHand = fn (): float => (float) $widget->fresh()->qty_on_hand_cached;

    // 20 sold at 10.00, costing 5.00 each.
    $receipt = ($this->sale)([['item_id' => $widget->id, 'quantity' => '20', 'unit_price_cents' => 1000, 'account_id' => $this->sales->id]]);

    expect($onHand())->toBe(80.0)
        ->and(($this->ledger)())->toBe(['1200' => 20000, '1400' => 40000, '3000' => -50000, '4000' => -20000, '5000' => 10000]);

    // The money goes back. A credit memo changes what is owed, not what is on
    // the shelf, so the 20 units and their cost stay sold.
    ($this->refund)($receipt);

    expect($onHand())->toBe(80.0)
        ->and(($this->ledger)())->toBe(['1400' => 40000, '3000' => -50000, '5000' => 10000]);

    // The goods come back: a stock adjustment for the 20 at what they cost
    // puts them on the shelf again and takes their cost out of cost of goods sold.
    $returned = StockAdjustment::create(['adjustment_no' => 'ADJ-RETURN', 'adjustment_date' => '2026-05-25', 'reason' => StockAdjustmentReason::Other]);
    $returned->lines()->create(['item_id' => $widget->id, 'qty_change' => '20', 'unit_cost_cents' => 500, 'line_order' => 0]);
    app(StockAdjustmentPoster::class)->post($returned->fresh('lines.item'));

    expect($onHand())->toBe(100.0)
        ->and(($this->ledger)())->toBe(['1400' => 50000, '3000' => -50000])
        ->and(($this->sound)())->toBe(0);
});

it('refunds a sale a deposit already holds, and the refund nets into the next deposit', function () {
    $deposit = function (array $lines, string $date): Model {
        $deposit = app(SaveDeposit::class)->handle(['bank_account_id' => $this->bank->id, 'deposit_date' => $date, 'lines' => $lines]);
        app(DepositPoster::class)->post($deposit);

        return $deposit->fresh();
    };

    // Monday's sale reaches the bank in Tuesday's payout.
    $monday = ($this->mugs)();
    $deposit([['sales_receipt_id' => $monday->id]], '2026-05-21');

    expect(($this->ledger)())->toBe(['1000' => 5040, '2200' => -240, '4000' => -4800]);

    // It is refunded on Wednesday, while a second sale comes in. The deposit
    // that holds Monday's sale doesn't stand in the way: the refund is its own
    // credit memo and its own negative receipt, out of Undeposited Funds.
    ['receipt' => $refund] = ($this->refund)($monday, ['refund_date' => '2026-05-22']);
    $wednesday = ($this->sale)(
        [['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]],
        ['receipt_date' => '2026-05-22'],
    );

    expect($refund->deposit_to_account_id)->toBe($this->uf->id)
        ->and(($this->ledger)())->toBe(['1000' => 5040, '1200' => 3360, '2200' => -400, '4000' => -8000]);

    // Thursday's payout is the second sale less the refund: 84.00 - 50.40.
    $payout = $deposit([['sales_receipt_id' => $wednesday->id], ['customer_receipt_id' => $refund->id]], '2026-05-23');

    expect((int) $payout->amount_cents)->toBe(3360)
        ->and((int) $payout->lines->firstWhere('customer_receipt_id', $refund->id)->amount_cents)->toBe(-5040)
        // Undeposited Funds is empty, and the bank holds the one sale that stands.
        ->and(($this->ledger)())->toBe(['1000' => 8400, '2200' => -400, '4000' => -8000])
        ->and((int) $this->uf->fresh()->balance_cents)->toBe(0)
        ->and(($this->receivable)($this->customer))->toBe(0)
        ->and(($this->sound)())->toBe(0);
});
