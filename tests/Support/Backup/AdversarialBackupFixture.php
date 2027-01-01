<?php

namespace Tests\Support\Backup;

use App\Actions\Accounting\SaveAccount;
use App\Actions\Assets\SaveAssetCategory;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Inventory\SaveStockAdjustment;
use App\Actions\MasterData\SaveTaxAgency;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Actions\Tax\SaveTaxReturnPayment;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\CostingMethod;
use App\Enums\EstimateResponse;
use App\Enums\FlatRateTreatment;
use App\Enums\FundType;
use App\Enums\ItemType;
use App\Enums\SalesTaxBucket;
use App\Enums\StatementLineMatchStatus;
use App\Enums\TaxAppliesTo;
use App\Enums\TaxReturnPaymentDirection;
use App\Enums\TaxReturnStatus;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BankImportProfile;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Classification;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\DocumentFolder;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\Fund;
use App\Models\InboxItem;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\JournalLine;
use App\Models\MemorizedReport;
use App\Models\PaymentMethod;
use App\Models\StockMovement;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnLine;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Inventory\ItemInventoryAccount;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\StockAdjustmentPoster;
use App\Services\Tax\FlatRateFigures;
use App\Services\Tax\FlatRateSchemeCalculator;
use App\Support\Api\ApiTombstones;
use App\Support\Banking\LastBankAccount;
use App\Support\Storage\StorageDisks;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * Adds to a seeded organization every shape of data a restore has got wrong,
 * so a round trip of it proves each one comes back right:
 *
 *  - references to rows created *later* (a voided entry's reversal, a parent
 *    account/contact/category/folder created after its child, a journal
 *    entry's source document, a stock movement's adjustment, an account's two
 *    default tax codes);
 *  - ids held inside JSON (FIFO layers an issue consumed, a reconciliation's
 *    marked lines, a tax return's excluded lines, remembered accounts, a saved
 *    report's filters);
 *  - a tax agency on the UK VAT Flat Rate Scheme (its rates, the two accounts
 *    a filed return posts to) and a filed return under it (the lines accounted
 *    for outside the scheme, ids inside JSON, beside the frozen calculation);
 *  - QuickBooks-style Subtotal, Discount and Payment items and an invoice using
 *    them: line types, a percentage discount's rate, null-account subtotal
 *    lines, and the customer payment its Payment line recorded (paid_on_invoice_id
 *    and payment_item_id pointing back at the invoice and the item);
 *  - audit rows about records deleted since (a reposted invoice's old lines);
 *  - a deleted transaction: its tombstone and the audit row naming it, whose
 *    journal entry and invoice are gone;
 *  - files (logos, an invoice attachment, an inbox document, and an attachment
 *    whose record no longer exists);
 *  - the tables backups once left out (budgets, the bank feed);
 *  - soft-deleted rows and a hidden column (the employee portal password);
 *  - an emailed estimate the customer answered, whose link's hash stays out
 *    of the bundle;
 *  - business use of mixed-use expenses: the company setting (settings JSON),
 *    an account's percent, and expense and bill lines that keep the receipt
 *    beside the share they book;
 *  - tax as an online shop charged it: an invoice, a sales receipt and a credit
 *    memo whose prices include tax, with a tax amount stated on a line (one of
 *    them negative, one zero) and a line discount that is an amount;
 *  - a sales receipt refunded in part: the refund's credit memo names the
 *    receipt it gives back (credit_memos.sales_receipt_id), keeps a fund on its
 *    line, and is paid back by a negative customer receipt that names it;
 *  - an invoice and a voided sales receipt that come to 0.00, whose journal
 *    entries hold nothing but zero lines;
 *  - an API key an app collected through the connect link, which records the
 *    host it was sent to (the key itself comes back revoked, as every key does);
 *  - an integration's `metadata` on a record of every kind the API serves,
 *    holding what looks like one of our ids but is only the integration's text.
 *
 * Each call to the methods the seeder doesn't make goes through the same
 * actions and posters the app uses, where one exists.
 */
final class AdversarialBackupFixture
{
    public static function apply(Company $company): void
    {
        $owner = $company->owner() ?? User::query()->firstOrFail();

        Auth::login($owner);
        app()->instance('current_company', $company);

        try {
            $ctx = self::context($company);

            self::inventory($company, $ctx);
            self::voidsAndReposts($ctx);
            self::specialLines($ctx);
            self::deletedTransaction($ctx);
            self::reparenting($company, $ctx);
            self::files($company, $owner, $ctx);
            self::jsonIds($company, $owner, $ctx);
            self::flatRateScheme($company, $owner, $ctx);
            self::bankFeedAndBudgets($company, $owner, $ctx);
            self::softDeletesAndHiddenColumns($company, $ctx);
            self::businessUse($company, $ctx);
            self::emailedEstimate($company, $owner);
            self::taxAsCharged($ctx);
            self::refundedSalesReceipt($ctx);
            self::salesForNothing($ctx);
            self::connectedApiKey($company, $owner);
            self::metadata($ctx);
        } finally {
            Auth::logout();
            app()->forgetInstance('current_company');
        }
    }

    /**
     * @return array{revenue: Account, expense: Account, bank: Account, customer: Contact, vendor: Contact, tax_code_id: ?int}
     */
    private static function context(Company $company): array
    {
        return [
            'revenue' => Account::query()->where('type', AccountType::Income)->orderBy('id')->firstOrFail(),
            'expense' => Account::query()->where('type', AccountType::Expense)->orderBy('id')->firstOrFail(),
            'bank' => Account::query()->where('subtype', AccountSubtype::Bank)->orderBy('id')->firstOrFail(),
            'customer' => Contact::query()->where('is_customer', true)->orderBy('id')->firstOrFail(),
            'vendor' => Contact::query()->where('is_vendor', true)->orderBy('id')->firstOrFail(),
            'tax_code_id' => null,
        ];
    }

    /**
     * FIFO stock in two cost layers, then a sale that consumes both: the
     * issue's movement records the layers it drew down (consumed_layers →
     * stock_layers, a table restored after stock_movements). And an item given
     * another inventory account once it was gone, whose movements, from an older
     * version, then name the one it had.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function inventory(Company $company, array $ctx): void
    {
        $company->forceFill(['costing_method' => CostingMethod::Fifo])->save();

        $widget = Item::factory()->tracked()->create([
            'company_id' => $company->id,
            'name' => 'Backup Widget',
            'default_price_cents' => 5000,
        ]);

        $gadget = Item::factory()->tracked()->create(['company_id' => $company->id, 'name' => 'Backup Gadget']);
        $hadAccount = (int) ($gadget->inventory_asset_account_id ?? $company->default_inventory_asset_account_id);

        foreach ([1, -1] as $qty) {
            app(StockAdjustmentPoster::class)->post(app(SaveStockAdjustment::class)->handle([
                'adjustment_date' => now()->subDays(45)->toDateString(),
                'reason' => 'recount',
                'lines' => [['item_id' => $gadget->id, 'qty_change' => $qty, 'unit_cost_cents' => 900]],
            ]));
        }

        StockMovement::query()->where('item_id', $gadget->id)->update(['inventory_account_id' => null, 'cogs_account_id' => null]);
        $otherStock = Account::create(['code' => '1498', 'name' => 'Other stock', 'is_active' => true, 'subtype' => AccountSubtype::Inventory, 'type' => AccountType::Asset, 'normal_balance' => AccountType::Asset->normalBalance()]);
        app(ItemInventoryAccount::class)->change($gadget, $hadAccount, (int) $otherStock->id);
        $gadget->update(['inventory_asset_account_id' => $otherStock->id]);

        foreach ([[4, 1000, 40], [6, 1500, 35]] as [$qty, $cost, $daysAgo]) {
            $adjustment = app(SaveStockAdjustment::class)->handle([
                'adjustment_date' => now()->subDays($daysAgo)->toDateString(),
                'reason' => 'opening_balance',
                'notes' => 'Layer at '.$cost,
                'lines' => [['item_id' => $widget->id, 'qty_change' => $qty, 'unit_cost_cents' => $cost]],
            ]);
            app(StockAdjustmentPoster::class)->post($adjustment);
        }

        $sale = app(SaveInvoice::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'invoice_date' => now()->subDays(10)->toDateString(),
            'lines' => [[
                'item_id' => $widget->id,
                'account_id' => $ctx['revenue']->id,
                'description' => 'Widgets',
                'quantity' => 6,
                'unit_price_cents' => 5000,
            ]],
        ]);
        app(InvoicePoster::class)->post($sale);
    }

    /**
     * A voided invoice (its entry points forward at the reversal) and a
     * reposted one (its old lines are deleted; their audit rows remain).
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function voidsAndReposts(array $ctx): void
    {
        $line = fn (int $qty): array => [
            'account_id' => $ctx['revenue']->id,
            'description' => 'Services',
            'quantity' => $qty,
            'unit_price_cents' => 10000,
        ];

        $toVoid = app(SaveInvoice::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'invoice_date' => now()->subDays(9)->toDateString(),
            'lines' => [$line(2)],
        ]);
        app(InvoicePoster::class)->post($toVoid);
        app(InvoicePoster::class)->void($toVoid->fresh());

        $toRepost = app(SaveInvoice::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'invoice_date' => now()->subDays(8)->toDateString(),
            'lines' => [$line(1)],
        ]);
        app(InvoicePoster::class)->post($toRepost);

        $toRepost = app(SaveInvoice::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'invoice_date' => now()->subDays(8)->toDateString(),
            'lines' => [$line(3), $line(1)],
        ], $toRepost->fresh());
        app(InvoicePoster::class)->repost($toRepost->fresh());
    }

    /**
     * Subtotal, Discount and Payment items on one posted invoice: the payment
     * its Payment line recorded is a customer receipt pointing back at the
     * invoice (paid_on_invoice_id) and the Payment item (payment_item_id).
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function specialLines(array $ctx): void
    {
        $undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds)->orderBy('id')->firstOrFail();

        $subtotal = Item::factory()->create(['name' => 'Backup Subtotal', 'type' => ItemType::Subtotal, 'income_account_id' => null, 'default_price_cents' => 0]);
        $discount = Item::factory()->create(['name' => 'Backup 10% off', 'type' => ItemType::Discount, 'income_account_id' => $ctx['revenue']->id, 'default_price_cents' => 0, 'default_rate_pct' => '10']);
        $payment = Item::factory()->create(['name' => 'Backup deposit', 'type' => ItemType::Payment, 'income_account_id' => null, 'deposit_account_id' => $undeposited->id, 'payment_method_id' => PaymentMethod::query()->orderBy('id')->value('id')]);

        $invoice = app(SaveInvoice::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'invoice_date' => now()->subDays(7)->toDateString(),
            'lines' => [
                ['account_id' => $ctx['revenue']->id, 'description' => 'Design', 'quantity' => 1, 'unit_price_cents' => 20000],
                ['account_id' => $ctx['revenue']->id, 'description' => 'Print', 'quantity' => 2, 'unit_price_cents' => 5000],
                ['item_id' => $subtotal->id],
                ['item_id' => $discount->id],
                ['item_id' => $payment->id, 'unit_price_cents' => 10000],
            ],
        ]);
        app(InvoicePoster::class)->post($invoice);
    }

    /**
     * A posted invoice deleted through TransactionDeleter: its journal entry
     * and lines are gone, the audit rows about posting it point at nothing,
     * and the tombstone plus the deletion's audit row (whose auditable is the
     * tombstone) must restore and keep verifying.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function deletedTransaction(array $ctx): void
    {
        $mistake = app(SaveInvoice::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'invoice_date' => now()->subDays(7)->toDateString(),
            'lines' => [[
                'account_id' => $ctx['revenue']->id,
                'description' => 'Entered by mistake',
                'quantity' => 1,
                'unit_price_cents' => 2500,
            ]],
        ]);
        app(InvoicePoster::class)->post($mistake);

        app(TransactionDeleter::class)->delete($mistake->fresh(), 'Entered on the wrong customer');
    }

    /**
     * Sales documents that record tax as another system charged it, posted: the
     * prices_include_tax flag on all three, and on their lines a stated tax
     * (positive, negative and zero, beside lines with none) and a discount held
     * as an amount with no percentage. The tax code belongs to an agency of its
     * own, so no return filed elsewhere in this fixture locks the dates.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function taxAsCharged(array $ctx): void
    {
        $undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds)->orderBy('id')->firstOrFail();
        $agency = app(SaveTaxAgency::class)->handle(['name' => 'Backup Shop Tax Agency']);

        $code = fn (string $name, int $basisPoints): TaxCode => TaxCode::query()->create([
            'code' => $name,
            'name' => $name,
            'rate_basis_points' => $basisPoints,
            'agency_id' => $agency->id,
            'applies_to' => TaxAppliesTo::Both,
            'is_recoverable' => true,
            'is_active' => true,
        ]);
        $first = $code('BKP-SHOP-5', 500);
        $second = $code('BKP-SHOP-7', 700);
        $date = now()->subDays(3)->toDateString();
        $line = ['account_id' => $ctx['revenue']->id, 'tax_code_id' => $first->id];

        $receipt = app(SaveSalesReceipt::class)->handle([
            'receipt_date' => $date,
            'deposit_to_account_id' => $undeposited->id,
            'reference' => 'ch_backup_shop',
            'prices_include_tax' => true,
            'lines' => [
                [...$line, 'description' => 'Mugs', 'quantity' => 2, 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'secondary_tax_code_id' => $second->id, 'tax_override_cents' => 121, 'secondary_tax_override_cents' => 168],
                [...$line, 'description' => 'Shipping', 'quantity' => 1, 'unit_price_cents' => 850, 'secondary_tax_code_id' => $second->id],
                [...$line, 'description' => 'Gift wrap, untaxed by the shop', 'quantity' => 1, 'unit_price_cents' => 300, 'tax_override_cents' => 0],
            ],
        ]);
        app(SalesReceiptPoster::class)->post($receipt);

        $invoice = app(SaveInvoice::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'invoice_date' => $date,
            'prices_include_tax' => true,
            'lines' => [
                [...$line, 'description' => 'Wholesale order', 'quantity' => 3, 'unit_price_cents' => 10500, 'tax_override_cents' => 1501],
                [...$line, 'description' => 'Loyalty credit', 'quantity' => 1, 'unit_price_cents' => -2100, 'tax_override_cents' => -99],
            ],
        ]);
        app(InvoicePoster::class)->post($invoice);

        $memo = app(SaveCreditMemo::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'credit_memo_date' => $date,
            'prices_include_tax' => true,
            'lines' => [
                [...$line, 'description' => 'One returned', 'quantity' => 1, 'unit_price_cents' => 10500, 'line_discount_cents' => 500, 'tax_override_cents' => 476],
            ],
        ]);
        app(CreditMemoPoster::class)->post($memo);
    }

    /**
     * A sales receipt with one of its two lines refunded through
     * RefundSalesReceipt: a posted credit memo that names the receipt, with
     * the fund of the line it gives back, and the card refund that pays it.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function refundedSalesReceipt(array $ctx): void
    {
        $undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds)->orderBy('id')->firstOrFail();
        $fund = Fund::query()->create(['name' => 'Backup Refund Fund', 'fund_type' => FundType::Restricted, 'is_default' => false, 'is_active' => true]);
        $line = ['account_id' => $ctx['revenue']->id, 'quantity' => 1, 'fund_id' => $fund->id];

        $receipt = app(SaveSalesReceipt::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'receipt_date' => now()->subDays(3)->toDateString(),
            'deposit_to_account_id' => $undeposited->id,
            'reference' => 'ch_backup_refunded',
            'lines' => [
                [...$line, 'description' => 'Teapot', 'unit_price_cents' => 8000],
                [...$line, 'description' => 'Tea towel', 'unit_price_cents' => 1250],
            ],
        ]);
        app(SalesReceiptPoster::class)->post($receipt);

        app(RefundSalesReceipt::class)->handle($receipt, [
            'refund_date' => now()->subDays(2)->toDateString(),
            'reference' => 're_backup_refunded',
            'lines' => [[...$line, 'description' => 'Tea towel', 'unit_price_cents' => 1250]],
        ]);
    }

    /**
     * Two services given away: an invoice and a voided sales receipt, each
     * posted with a total of 0.00, so every line of its journal entry (and of
     * the reversal) is zero.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function salesForNothing(array $ctx): void
    {
        $lines = [['account_id' => $ctx['revenue']->id, 'description' => 'First visit, free', 'quantity' => 1, 'unit_price_cents' => 0]];

        app(InvoicePoster::class)->post(app(SaveInvoice::class)->handle([
            'contact_id' => $ctx['customer']->id,
            'invoice_date' => now()->subDays(3)->toDateString(),
            'lines' => $lines,
        ]));

        $receipt = app(SaveSalesReceipt::class)->handle([
            'receipt_date' => now()->subDays(3)->toDateString(),
            'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::UndepositedFunds)->orderBy('id')->firstOrFail()->id,
            'lines' => $lines,
        ]);
        app(SalesReceiptPoster::class)->post($receipt);
        app(SalesReceiptPoster::class)->void($receipt->fresh());
    }

    /**
     * Business use of mixed-use expenses: decimal percents and the receipt
     * amounts on a posted expense line and a draft bill line.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function businessUse(Company $company, array $ctx): void
    {
        // Fresh: earlier steps wrote other keys of the settings JSON.
        $company->refresh()->setBusinessUseTracking(true);
        $ctx['expense']->forceFill(['business_use_percent' => '60'])->save();

        $expense = app(SaveExpense::class)->handle([
            'payment_account_id' => $ctx['bank']->id,
            'expense_date' => now()->toDateString(),
            'payee_name' => 'Backup Phone Co',
            'lines' => [[
                'account_id' => $ctx['expense']->id,
                'description' => 'Home phone',
                'amount_cents' => 10000,
                'business_use_percent' => '60',
            ]],
        ]);
        app(ExpensePoster::class)->post($expense);

        app(SaveBill::class)->handle([
            'contact_id' => $ctx['vendor']->id,
            'bill_date' => now()->toDateString(),
            'lines' => [[
                'account_id' => $ctx['expense']->id,
                'description' => 'Home office electricity',
                'quantity' => '2',
                'unit_price_cents' => 4500,
                'business_use_percent' => '33.33',
            ]],
        ]);
    }

    /**
     * Each self-referencing tree with a parent created after its child, so
     * the parent's id is higher and it restores after the child.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function reparenting(Company $company, array $ctx): void
    {
        $newerParent = $ctx['expense']->replicate(['parent_id', 'balance_cents']);
        $newerParent->forceFill(['name' => 'Backup Parent Expense', 'code' => '6999', 'is_system' => false])->save();
        $ctx['expense']->forceFill(['parent_id' => $newerParent->id])->save();

        // An account's two default taxes: tax codes restore after accounts, so
        // both columns are patched in after the table loop.
        $taxCodeIds = TaxCode::query()->orderBy('id')->limit(2)->pluck('id')->all();
        $newerParent->forceFill(['default_tax_code_id' => $taxCodeIds[0], 'default_secondary_tax_code_id' => $taxCodeIds[1]])->save();

        $newerContact = Contact::factory()->customer()->create(['company_id' => $company->id, 'display_name' => 'Backup Parent Customer']);
        $ctx['customer']->forceFill(['parent_id' => $newerContact->id])->save();

        $child = ItemCategory::query()->forceCreate(['company_id' => $company->id, 'name' => 'Backup Child Category']);
        $parent = ItemCategory::query()->forceCreate(['company_id' => $company->id, 'name' => 'Backup Parent Category']);
        $child->forceFill(['parent_id' => $parent->id])->save();

        $childFolder = DocumentFolder::factory()->create(['company_id' => $company->id, 'name' => 'Backup Child Folder']);
        $parentFolder = DocumentFolder::factory()->create(['company_id' => $company->id, 'name' => 'Backup Parent Folder']);
        $childFolder->forceFill(['parent_folder_id' => $parentFolder->id])->save();
    }

    /**
     * Logos, an attachment on an invoice, an inbox document (attached to the
     * inbox item, which restores after attachments) promoted to a bill, and an
     * attachment whose record was deleted before the backup.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function files(Company $company, User $owner, array $ctx): void
    {
        Storage::disk(StorageDisks::logos())->put('company-logos/backup-logo.png', tinyPng('logo-bytes'));
        Storage::disk(StorageDisks::logos())->put('company-logos/backup-document-logo.png', tinyPng('document-logo-bytes'));
        $company->forceFill([
            'logo_path' => 'company-logos/backup-logo.png',
            'document_logo_path' => 'company-logos/backup-document-logo.png',
        ])->save();

        $disk = StorageDisks::attachments();
        $invoice = Invoice::query()->orderBy('id')->firstOrFail();

        $attach = function (string $type, int $id, string $name, string $bytes) use ($company, $owner, $disk): Attachment {
            $path = "attachments/{$company->id}/".uniqid().'_'.$name;
            Storage::disk($disk)->put($path, $bytes);

            return Attachment::query()->create([
                'company_id' => $company->id,
                'attachable_type' => $type,
                'attachable_id' => $id,
                'disk' => $disk,
                'path' => $path,
                'original_filename' => $name,
                'mime_type' => 'application/pdf',
                'size_bytes' => strlen($bytes),
                'uploaded_by_id' => $owner->id,
            ]);
        };

        $attach(Invoice::class, $invoice->id, 'signed-invoice.pdf', 'signed invoice bytes');

        $bill = Bill::query()->orderBy('id')->firstOrFail();
        $inbox = InboxItem::query()->create([
            'company_id' => $company->id,
            'source' => 'upload',
            'status' => 'promoted',
            'original_filename' => 'receipt.pdf',
            'mime' => 'application/pdf',
            'suggested_contact_id' => $ctx['vendor']->id,
            'suggested_document_type' => 'bill',
            'promoted_document_type' => 'bill',
            'promoted_document_id' => $bill->id,
            'created_by_user_id' => $owner->id,
        ]);
        $document = $attach(InboxItem::class, $inbox->id, 'receipt.pdf', 'inbox receipt bytes');
        $inbox->forceFill(['attachment_id' => $document->id])->save();

        // The invoice this was attached to is gone; nothing to attach it to.
        $attach(Invoice::class, 9_999_999, 'orphan.pdf', 'orphan bytes');
    }

    /**
     * Ids stored inside JSON columns.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function jsonIds(Company $company, User $owner, array $ctx): void
    {
        $bankLineIds = JournalLine::query()
            ->whereHas('journalEntry', fn ($q) => $q->where('company_id', $company->id))
            ->where('account_id', $ctx['bank']->id)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        BankReconciliation::query()->where('account_id', $ctx['bank']->id)->orderBy('id')->firstOrFail()
            ->forceFill(['marked_line_ids' => array_slice($bankLineIds, 0, 3)])->save();

        $revenueLineIds = JournalLine::query()
            ->whereHas('journalEntry', fn ($q) => $q->where('company_id', $company->id))
            ->where('account_id', $ctx['revenue']->id)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        TaxReturn::query()->forceCreate([
            'company_id' => $company->id,
            'tax_agency_id' => TaxAgency::query()->orderBy('id')->firstOrFail()->id,
            'tax_return_no' => 'TR-BACKUP-1',
            'period_start' => now()->startOfQuarter()->subQuarter()->toDateString(),
            'period_end' => now()->startOfQuarter()->subDay()->toDateString(),
            'status' => TaxReturnStatus::Draft,
            'collected_cents' => 0,
            'paid_cents' => 0,
            'net_cents' => 0,
            'excluded_journal_line_ids' => array_slice($revenueLineIds, 0, 2),
        ]);

        $company->fresh()->setReconciliationDefaults($ctx['bank']->id, [
            'service_charge_account_id' => $ctx['expense']->id,
            'interest_account_id' => $ctx['revenue']->id,
        ]);

        LastBankAccount::remember($company, $ctx['bank']->id);

        MemorizedReport::factory()->create([
            'company_id' => $company->id,
            'user_id' => $owner->id,
            'settings' => ['accountId' => $ctx['expense']->id, 'contactId' => $ctx['customer']->id, 'perPage' => 50],
        ]);
    }

    /**
     * A tax agency on HMRC's Flat Rate Scheme, and a return filed under it.
     *
     * The period is cut three ways, so the frozen calculation holds each kind
     * of segment: the days before joining (no rate), the first-year rate, and
     * the full rate. The return keeps the lines accounted for outside the
     * scheme as journal line ids, a different pair from the ones TR-BACKUP-1
     * leaves out, so each list has to come back on its own lines.
     *
     * The scheme is written straight onto the agency: it is a UK VAT setting
     * SaveTaxAgency refuses for this Canadian organization, and a restore
     * copies the rows whatever the jurisdiction.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function flatRateScheme(Company $company, User $owner, array $ctx): void
    {
        $start = CarbonImmutable::now()->startOfQuarter()->subQuarter();
        $end = $start->endOfQuarter();

        $scheme = new FlatRateScheme([
            ['from' => $start->addMonth()->toDateString(), 'basis_points' => FlatRateScheme::DEFAULT_BASIS_POINTS - FlatRateScheme::FIRST_YEAR_DISCOUNT_BASIS_POINTS],
            ['from' => $start->addMonths(2)->toDateString(), 'basis_points' => FlatRateScheme::DEFAULT_BASIS_POINTS],
        ]);

        $account = fn (string $code, string $name, AccountSubtype $subtype): Account => app(SaveAccount::class)->handle([
            'code' => $code,
            'name' => $name,
            'subtype' => $subtype->value,
            'is_active' => true,
        ]);

        $agency = app(SaveTaxAgency::class)->handle(['name' => 'Backup Flat Rate Agency']);
        $agency->forceFill([
            'flat_rate_scheme' => $scheme->toArray(),
            'flat_rate_income_account_id' => $account('4998', SaveTaxAgency::FLAT_RATE_INCOME_ACCOUNT_NAME, AccountSubtype::Income)->id,
            'flat_rate_expense_account_id' => $account('6998', SaveTaxAgency::FLAT_RATE_EXPENSE_ACCOUNT_NAME, AccountSubtype::Expense)->id,
        ])->save();

        // Per segment: normal rules, then £6,000 of sales including VAT at each rate.
        $amounts = [
            ['outside_vat_on_sales_cents' => 50_000, 'outside_net_sales_cents' => 250_000, 'outside_input_vat_cents' => 10_000, 'outside_net_purchases_cents' => 50_000],
            ['turnover_cents' => 600_000, 'vat_charged_cents' => 100_000, 'input_vat_not_reclaimed_cents' => 4_000],
            // A £5,000 + VAT capital purchase, reclaimed outside the scheme.
            ['turnover_cents' => 600_000, 'vat_charged_cents' => 100_000, 'outside_input_vat_cents' => 100_000, 'outside_net_purchases_cents' => 500_000],
        ];

        $segments = [];

        foreach ($scheme->segmentsFor($start, $end) as $i => $segment) {
            $segments[] = $segment + $amounts[$i] + [
                'flat_rate_vat_cents' => $segment['basis_points'] === null
                    ? 0
                    : FlatRateSchemeCalculator::flatRateVat($amounts[$i]['turnover_cents'], $segment['basis_points']),
            ];
        }

        $figures = FlatRateFigures::fromArray(['segments' => $segments]);
        $collected = $figures->vatChargedCents() + $figures->outsideVatOnSalesCents();
        $paid = $figures->inputVatNotReclaimedCents() + $figures->outsideInputVatCents();

        $revenueLineIds = JournalLine::query()
            ->whereHas('journalEntry', fn ($q) => $q->where('company_id', $company->id))
            ->where('account_id', $ctx['revenue']->id)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $outsideLineIds = array_slice($revenueLineIds, 2, 2);

        $return = TaxReturn::query()->forceCreate([
            'company_id' => $company->id,
            'tax_agency_id' => $agency->id,
            'tax_return_no' => 'TR-BACKUP-2',
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'status' => TaxReturnStatus::Filed,
            'collected_cents' => $collected,
            'paid_cents' => $paid,
            'net_cents' => $collected - $paid + $figures->effectOnNetCents(),
            'outside_scheme_journal_line_ids' => $outsideLineIds,
            'flat_rate' => $figures->toArray(),
            'filed_at' => now(),
            'filed_by_user_id' => $owner->id,
        ]);

        // The snapshot of those two lines, each with the treatment the scheme
        // gave it frozen on the line: one ticked, one following its original.
        $treatments = [FlatRateTreatment::Outside, FlatRateTreatment::OutsideWithOriginal];

        foreach (JournalLine::query()->whereIn('id', $outsideLineIds)->with('journalEntry')->orderBy('id')->get() as $order => $line) {
            TaxReturnLine::query()->forceCreate([
                'tax_return_id' => $return->id,
                'journal_line_id' => $line->id,
                'journal_entry_id' => $line->journal_entry_id,
                'bucket' => SalesTaxBucket::Collected->value,
                'amount_cents' => (int) $line->credit_cents - (int) $line->debit_cents,
                'entry_no' => $line->journalEntry->entry_no,
                'entry_date' => $line->journalEntry->entry_date->toDateString(),
                'source_type' => $line->journalEntry->source_type,
                'source_id' => $line->journalEntry->source_id,
                'doc_label' => 'Backup flat rate line '.($order + 1),
                'is_reversal' => $order === 1,
                'flat_rate_treatment' => $treatments[$order]->value,
                'line_order' => $order,
            ]);
        }
    }

    /**
     * The tables backups used to leave out.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function bankFeedAndBudgets(Company $company, User $owner, array $ctx): void
    {
        $budget = Budget::query()->forceCreate([
            'company_id' => $company->id,
            'name' => 'Backup Budget',
            'fiscal_year' => (int) now()->year,
        ]);
        BudgetLine::query()->forceCreate([
            'company_id' => $company->id,
            'budget_id' => $budget->id,
            'account_id' => $ctx['expense']->id,
            'line_order' => 0,
            'month_1_cents' => 12_000,
            'month_7_cents' => 34_500,
        ]);

        $profile = BankImportProfile::factory()->create([
            'company_id' => $company->id,
            'account_id' => $ctx['bank']->id,
            'created_by_user_id' => $owner->id,
        ]);

        $import = BankStatementImport::factory()->create([
            'company_id' => $company->id,
            'account_id' => $ctx['bank']->id,
            'bank_import_profile_id' => $profile->id,
            'created_by_user_id' => $owner->id,
        ]);

        $matchedLine = JournalLine::query()
            ->whereHas('journalEntry', fn ($q) => $q->where('company_id', $company->id))
            ->where('account_id', $ctx['bank']->id)
            ->orderBy('id')
            ->firstOrFail();

        BankStatementLine::factory()->create([
            'company_id' => $company->id,
            'bank_statement_import_id' => $import->id,
            'account_id' => $ctx['bank']->id,
            'match_status' => StatementLineMatchStatus::Matched,
            'matched_journal_line_id' => $matchedLine->id,
        ]);

        $bill = Bill::query()->orderBy('id')->firstOrFail();

        BankStatementLine::factory()->create([
            'company_id' => $company->id,
            'bank_statement_import_id' => $import->id,
            'account_id' => $ctx['bank']->id,
            'match_status' => StatementLineMatchStatus::Unmatched,
            'suggested_account_id' => $ctx['expense']->id,
            'suggested_contact_id' => $ctx['vendor']->id,
            'suggested_class_id' => Classification::query()->create(['name' => 'Bank feed draft', 'is_active' => true])->id,
            'memo' => 'Supplies for the spring fair',
            'drafted_at' => now(),
            'suggested_bill_allocations' => [['bill_id' => $bill->id, 'amount_cents' => 100]],
        ]);

        // Money in offered to an invoice, with an entry someone said it is not.
        BankStatementLine::factory()->create([
            'company_id' => $company->id,
            'bank_statement_import_id' => $import->id,
            'account_id' => $ctx['bank']->id,
            'amount_cents' => 100,
            'match_status' => StatementLineMatchStatus::Unmatched,
            'suggested_invoice_allocations' => [['invoice_id' => Invoice::query()->orderBy('id')->firstOrFail()->id, 'amount_cents' => 100]],
            'rejected_journal_entry_ids' => [$matchedLine->journal_entry_id],
        ]);
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private static function softDeletesAndHiddenColumns(Company $company, array $ctx): void
    {
        InboxItem::query()->create([
            'company_id' => $company->id,
            'source' => 'upload',
            'status' => 'pending',
            'original_filename' => 'discarded.pdf',
            'mime' => 'application/pdf',
        ])->delete();

        $employee = Contact::factory()->create(['company_id' => $company->id, 'display_name' => 'Backup Employee', 'is_employee' => true]);
        DB::table('contacts')->where('id', $employee->id)->update(['portal_password' => Hash::make('portal-secret')]);
    }

    private static function connectedApiKey(Company $company, User $owner): void
    {
        CompanyApiKey::mint($company, 'Backup Shop', $owner->id, ['sales:write', 'items:read'])['key']
            ->forceFill(['connected_app_host' => 'shop.example:8443'])
            ->save();
    }

    /**
     * One record of each kind, so a table whose column a backup left out fails
     * the round trip: the kinds the demo has none of are made here. Webhook
     * endpoints aren't backed up.
     *
     * @param  array<string, mixed>  $ctx
     */
    private static function metadata(array $ctx): void
    {
        app(SaveAssetCategory::class)->handle(['name' => 'Backup vehicles']);
        app(SaveDeposit::class)->handle([
            'bank_account_id' => $ctx['bank']->id,
            'deposit_date' => now()->subDays(3)->toDateString(),
            'lines' => [['account_id' => $ctx['revenue']->id, 'amount_cents' => 2_500]],
        ]);
        app(SaveSalesReceipt::class)->handle([
            'receipt_date' => now()->subDays(3)->toDateString(),
            'deposit_to_account_id' => $ctx['bank']->id,
            'lines' => [['account_id' => $ctx['revenue']->id, 'description' => 'Counter sale', 'quantity' => '1', 'unit_price_cents' => 4_000]],
        ]);
        app(SaveTaxReturnPayment::class)->handle([
            'tax_return_id' => TaxReturn::query()->where('status', TaxReturnStatus::Filed)->orderBy('id')->firstOrFail()->id,
            'payment_date' => now()->subDays(3)->toDateString(),
            'direction' => TaxReturnPaymentDirection::Outgoing->value,
            'bank_account_id' => $ctx['bank']->id,
            'net_amount_cents' => 1_200,
        ]);

        foreach (array_keys(ApiTombstones::MODELS) as $model) {
            if ($model === WebhookEndpoint::class) {
                continue;
            }

            $model::query()->orderBy('id')->firstOrFail()->forceFill(['metadata' => [
                'woo_order_id' => '10482',
                'account_id' => (string) $ctx['bank']->id,
                'note' => 'Café ☕ "quoted" \\ /',
                'empty' => '',
                '7' => ' spaces kept ',
            ]])->save();
        }
    }

    private static function emailedEstimate(Company $company, User $owner): void
    {
        $estimate = Estimate::query()->orderBy('id')->firstOrFail();

        $estimate->emails()->create([
            'company_id' => $company->id,
            'user_id' => $owner->id,
            'sent_to' => 'buyer@example.test, partner@example.test',
            'cc' => 'copy@example.test',
            'subject' => 'Estimate for backup',
            'token_hash' => EstimateEmail::hashToken('backup-estimate-link'),
            'response' => EstimateResponse::Accepted,
            'responded_at' => now()->subDay()->startOfSecond(),
            'responder_name' => 'Backup Buyer',
            'response_note' => 'Go ahead.',
            'response_total_cents' => $estimate->total_cents,
        ]);
    }
}
