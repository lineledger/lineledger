<?php

namespace App\Actions\Sales;

use App\Enums\CreditMemoStatus;
use App\Enums\SalesDocumentKind;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CreditMemoLine;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DocumentContactGuard;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\ReceiptRowLocks;
use App\Services\Posting\SalesReceiptRefunds;
use App\Services\Tax\TaxAgencyGuard;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Sales\InvoiceCreditLines;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Builds or updates a credit memo header and its line items, recalculating
 * totals. Shared by the Livewire form and the API. Does NOT post — the caller
 * decides whether to hand the result to CreditMemoPoster.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:       int
 *   sales_rep_id:     ?int     (employee credited with the sale)
 *   credit_memo_no:   ?string  (null → auto-generated)
 *   credit_memo_date: string
 *   memo:             ?string
 *   customer_message: ?string
 *   fx_rate:          ?string  (foreign credit memo only: its own exchange rate, home
 *                              units per 1 foreign unit; null → keep the saved rate, or
 *                              lock the rate on file when it first posts)
 *   prices_include_tax: ?bool  (the lines' prices are gross and the tax is taken out of
 *                              them; absent or null → false on a new credit memo,
 *                              unchanged on an existing one)
 *   lines: array<int, array{
 *     item_id: ?int, account_id: int, description: ?string, service_date: ?string,
 *     quantity: string|int|float, unit_price_cents: int,
 *     line_discount_cents: ?int, line_discount_pct: ?string, tax_code_id: ?int,
 *     tax_override_cents: ?int, secondary_tax_code_id: ?int,
 *     secondary_tax_override_cents: ?int, class_id: ?int, location_id: ?int,
 *     fund_id: ?int
 *   }>
 *
 * fund_id is the fund the line posts to (a refund of a sales receipt carries the
 * fund of the line it gives back; see CreditMemoPoster::incomeByAccount()). The
 * credit memo form and the API have no field for it, so a line sent without the
 * key keeps the fund of the saved line it stands for.
 *
 * line_discount_pct wins over line_discount_cents; the amount alone is a fixed
 * amount off the line. tax_override_cents / secondary_tax_override_cents, when
 * non-null, is the tax for that tax code as stated ({@see SalesLineBuilder}).
 */
final class SaveCreditMemo
{
    /**
     * Header fields an update may leave out of $data, and they then stay as saved: the
     * API has no field for the customer message. Null clears one.
     */
    private const array KEPT_WHEN_LEFT_OUT = ['sales_rep_id', 'memo', 'customer_message'];

    public function __construct(
        protected SalesLineBuilder $lineBuilder,
        protected DocumentNumberGenerator $numbers,
        protected CreditMemoPoster $poster,
        protected FixedExchangeRate $fixedRates,
        protected SalesReceiptRefunds $salesReceiptRefunds,
        protected ReceiptRowLocks $locks,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  ?Model  $madeFrom  the document a new one is made from, whose line amounts and charged taxes it keeps ({@see KeptLineAmounts}, {@see InvoiceCreditLines})
     *
     * @throws PostingValidationException
     * @throws ValidationException an edit its refunds don't allow
     */
    public function handle(array $data, ?CreditMemo $memo = null, ?Model $madeFrom = null): CreditMemo
    {
        $existing = $memo && $memo->exists ? $memo : null;

        // An edit begins by locking the sales receipt this credit memo refunds,
        // if any, then the credit memo, which a refund of it locks too. What
        // $existing holds from there on is what the locked row holds.
        return $this->locks->transaction($existing, function () use ($data, $existing, $madeFrom): CreditMemo {
            if ($existing?->status === CreditMemoStatus::Void) {
                throw new PostingValidationException(__('The document is already voided, so it can\'t be voided, posted or edited again.'));
            }

            // A refund pays this customer's credit back: moved to another, the
            // credit would sit in one customer's receivable and the refund in the
            // other's.
            if ($existing && (int) $data['contact_id'] !== (int) $existing->contact_id && $existing->hasLiveRefunds()) {
                throw ValidationException::withMessages(['contact_id' => __('This credit memo has been refunded, so it can\'t move to another customer. Remove its refunds first.')]);
            }

            app(DocumentContactGuard::class)->ensureCanMove($existing, (int) $data['contact_id']);

            $company = app('current_company');

            if ($existing) {
                $data += $existing->only(self::KEPT_WHEN_LEFT_OUT);
            }

            $header = [
                'contact_id' => $data['contact_id'],
                'sales_rep_id' => $data['sales_rep_id'] ?? null,
                'credit_memo_date' => CarbonImmutable::parse($data['credit_memo_date'])->toDateString(),
                'memo' => $data['memo'] ?? null,
                'customer_message' => $data['customer_message'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // credit memo too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['credit_memo_no'] ?? null)) {
                $header['credit_memo_no'] = $data['credit_memo_no'];
            }

            // A credit memo keeps the currency it was created in. A rate sent
            // with it is this memo's own; one already saved stays unless replaced.
            $currencyCode = $existing
                ? $existing->getAttribute('currency_code')
                : $this->resolveCurrencyCode($company, $data);

            $header += DocumentExchangeRate::columns(
                ! $company->isHomeCurrency($currencyCode),
                $data['fx_rate'] ?? null,
                $existing?->getAttribute('fx_rate'),
                fixedReason: $this->fixedRates->reason($existing),
            );

            // Read before the header and the lines they depend on are rewritten.
            $kept = KeptLineAmounts::of($existing ?? $madeFrom);
            $pricesIncludeTax = $this->lineBuilder->pricesIncludeTax($data, $existing);
            $chargedTaxes = InvoiceCreditLines::chargedTaxes($existing ?? $madeFrom, $pricesIncludeTax);
            $header['prices_include_tax'] = $pricesIncludeTax;

            if ($existing) {
                $memo = $existing;
                $memo->update($header);
            } else {
                $memo = CreditMemo::create($header + [
                    'credit_memo_no' => $data['credit_memo_no']
                        ?? $this->numbers->next($company, CreditMemo::class, 'credit_memo_no', 'CM'),
                    'status' => CreditMemoStatus::Draft,
                    // Fixed at creation. Without a rate of its own, the rate on
                    // file is locked when it first posts.
                    'currency_code' => $currencyCode,
                ]);
            }

            $memo->rememberTaxCodesBeingReplaced();
            $lines = $existing ? $this->withSavedFunds($existing, $data['lines']) : $data['lines'];

            $memo->lines()->delete();
            // Lines are rewritten without touching the header: move its version.
            if (! $memo->wasRecentlyCreated) {
                $memo->bumpRowVersion();
            }

            foreach ($this->lineBuilder->build($lines, SalesDocumentKind::CreditMemo, passthrough: ['fund_id'], pricesIncludeTax: $pricesIncludeTax, kept: $kept, chargedTaxes: $chargedTaxes) as $row) {
                $memo->lines()->create($row);
            }

            $memo->refresh();
            $memo->recalculateTotals();

            // Rejected inside this transaction, so an edit that would take a
            // refunded credit memo below its refunds writes nothing at all. Nor
            // does one whose tax has no agency, which could not be reposted.
            if ($memo->journal_entry_id !== null) {
                $this->poster->ensureTotalCoversRefunds($memo);
                TaxAgencyGuard::ensureSaleTaxCanPost($memo->lines);
            }

            // Nor can the credit memo of a sales receipt's refund grow past
            // what that sale has left to give back, or be dated before it.
            $this->salesReceiptRefunds->ensureWithinReceipt($memo);

            return $memo;
        });
    }

    /**
     * The lines of an edit, each without a fund_id key given the fund of the
     * saved line it stands for: the first one left with the same item, account
     * and description, or else the same item and account.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function withSavedFunds(CreditMemo $memo, array $lines): array
    {
        $saved = $memo->lines()->orderBy('line_order')->orderBy('id')->get();

        if ($saved->whereNotNull('fund_id')->isEmpty()) {
            return $lines;
        }

        foreach ([true, false] as $sameDescription) {
            foreach ($lines as $i => $line) {
                if (array_key_exists('fund_id', $line)) {
                    continue;
                }

                $match = $saved->search(fn (CreditMemoLine $old): bool => (int) $old->item_id === (int) ($line['item_id'] ?? 0)
                    && (! isset($line['account_id']) || (int) $old->account_id === (int) $line['account_id'])
                    && (! $sameDescription || (string) $old->description === (string) ($line['description'] ?? '')));

                if ($match !== false) {
                    $lines[$i]['fund_id'] = $saved->pull($match)->fund_id;
                }
            }
        }

        return $lines;
    }

    /**
     * The memo's currency: an explicit override, else the contact's currency.
     * Null for the home currency.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveCurrencyCode(Company $company, array $data): ?string
    {
        $code = $data['currency_code'] ?? Contact::find($data['contact_id'])?->currency_code;

        if ($code === null || $company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper($code);
    }
}
