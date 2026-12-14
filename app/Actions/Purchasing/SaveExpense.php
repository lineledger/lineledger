<?php

namespace App\Actions\Purchasing;

use App\Enums\ExpenseStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\TaxCode;
use App\Support\Accounting\AccountForeignCurrency;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Tax\BusinessUseShare;
use App\Support\Tax\InclusiveTaxSplit;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates a pay-now expense header and its line items, recalculating
 * the amount. Shared by the Livewire form and the API. Does NOT post — the
 * caller decides whether to hand the result to ExpensePoster.
 *
 * Only draft expenses may be edited; ExpensePoster has no repost path, so a
 * posted expense must be voided and recreated (mirrors the cheque flow).
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   payment_account_id: int       (bank asset, credit card, or loan liability — see Account::scopeExpensePaymentSources)
 *   payment_method_id:  ?int
 *   reference:          ?string   (confirmation / cheque number, optional)
 *   expense_date:       string
 *   payee_contact_id:   ?int
 *   payee_name:         ?string   (null → resolved from payee contact)
 *   memo:               ?string
 *   fx_rate:            ?string   (paid from a foreign-currency account only: the expense's
 *                                 own exchange rate, home units per 1 foreign unit; null →
 *                                 keep the saved rate, or lock the rate on file when it posts)
 *   lines: array<int, array{
 *     account_id: int, description: ?string, amount_cents: int,
 *     tax_code_id: ?int, tax_override_cents: ?int,
 *     secondary_tax_code_id: ?int, secondary_tax_override_cents: ?int,
 *     amount_includes_tax: ?bool, business_use_percent: string|int|float|null,
 *     class_id: ?int, location_id: ?int, fund_id: ?int
 *   }>
 *
 * tax_override_cents / secondary_tax_override_cents, when non-null, are the
 * exact taxes the user typed and win over the tax code's computed amount.
 *
 * amount_includes_tax, when true, means amount_cents is the GROSS the payee was
 * paid (a bank-statement amount). The gross is split into net + tax with
 * {@see InclusiveTaxSplit} and the taxes are stored as explicit overrides, so the
 * expense re-edits with the same cents and posts with its payment leg equal to
 * the gross. Explicit overrides still win (they are subtracted from the gross).
 *
 * business_use_percent, when set below 100 (Expense accounts only), makes every
 * figure above a RECEIPT figure: the line keeps the receipt's pre-tax amount in
 * full_amount_cents and its typed taxes as overrides, and stores only the
 * business share of the amount and of each tax, so the expense, its input tax
 * credit and the payment leg all post at that share. See {@see BusinessUseShare}.
 */
final class SaveExpense
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Expense $expense = null): Expense
    {
        return DB::transaction(function () use ($data, $expense): Expense {
            $payeeName = $data['payee_name'] ?? null;

            if (! $payeeName && ! empty($data['payee_contact_id'])) {
                $payeeName = Contact::find($data['payee_contact_id'])?->display_name;
            }

            $header = [
                'payment_account_id' => $data['payment_account_id'],
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'expense_date' => $data['expense_date'],
                'payee_contact_id' => $data['payee_contact_id'] ?? null,
                'payee_name' => $payeeName,
                'memo' => $data['memo'] ?? null,
            ];

            // An expense converts at its own rate, in the currency of the account
            // it is paid from. A rate sent with it replaces the saved one. One
            // saved for another currency, before the expense moved to another
            // account, means nothing now and goes, so the poster locks afresh.
            $company = app('current_company');
            $existing = $expense && $expense->exists ? $expense : null;
            $currency = AccountForeignCurrency::of($company, $data['payment_account_id']);

            $header += DocumentExchangeRate::columns(
                $currency !== null,
                $data['fx_rate'] ?? null,
                $existing?->getAttribute('fx_rate'),
                storedApplies: $existing !== null && AccountForeignCurrency::of($company, $existing->payment_account_id) === $currency,
            );

            if ($existing) {
                $expense = $existing;
                $expense->update($header);
            } else {
                $expense = Expense::create($header + [
                    'status' => ExpenseStatus::Draft,
                ]);
            }

            $expense->lines()->delete();

            foreach (array_values($data['lines']) as $index => $line) {
                $amountCents = (int) $line['amount_cents'];
                $taxCode = isset($line['tax_code_id'])
                    ? TaxCode::withoutGlobalScopes()->where('company_id', app('current_company')->id)->find($line['tax_code_id'])
                    : null;

                $secondaryTaxCode = isset($line['secondary_tax_code_id'])
                    ? TaxCode::withoutGlobalScopes()->where('company_id', app('current_company')->id)->find($line['secondary_tax_code_id'])
                    : null;

                // A tax amount only means something against a tax code: with no
                // code there is no agency to post it to, so the poster would skip
                // it and the rounding plug would quietly push it into an expense.
                $override = $taxCode !== null && isset($line['tax_override_cents']) ? (int) $line['tax_override_cents'] : null;
                $secondaryOverride = $secondaryTaxCode !== null && isset($line['secondary_tax_override_cents']) ? (int) $line['secondary_tax_override_cents'] : null;

                if (($line['amount_includes_tax'] ?? false) && ($taxCode !== null || $secondaryTaxCode !== null)) {
                    $split = InclusiveTaxSplit::split($amountCents, $taxCode, $secondaryTaxCode);

                    $taxCents = $override !== null ? (int) $override : $split['tax_cents'];
                    $secondaryTaxCents = $secondaryOverride !== null ? (int) $secondaryOverride : $split['secondary_tax_cents'];
                    $amountCents -= $taxCents + $secondaryTaxCents;

                    if ($amountCents <= 0) {
                        throw new PostingValidationException(__('The tax entered is more than the amount.'));
                    }

                    // Persist the split as explicit overrides so a re-save reproduces it.
                    $override = $taxCode !== null ? $taxCents : null;
                    $secondaryOverride = $secondaryTaxCode !== null ? $secondaryTaxCents : null;
                } else {
                    $taxCents = $override !== null
                        ? (int) $override
                        : ($taxCode ? $taxCode->taxFor($amountCents) : 0);

                    $secondaryTaxCents = $secondaryOverride !== null
                        ? (int) $secondaryOverride
                        : ($secondaryTaxCode ? $secondaryTaxCode->taxFor($amountCents) : 0);
                }

                // Everything so far is what the receipt says; book the business share.
                $percent = BusinessUseShare::normalize($line['business_use_percent'] ?? null);
                BusinessUseShare::assertAccount($percent, $line['account_id']);
                $fullAmountCents = $percent !== null ? $amountCents : null;
                $amountCents = BusinessUseShare::of($amountCents, $percent);
                $taxCents = BusinessUseShare::of($taxCents, $percent);
                $secondaryTaxCents = BusinessUseShare::of($secondaryTaxCents, $percent);

                $expense->lines()->create([
                    'account_id' => $line['account_id'],
                    'description' => $line['description'] ?? null,
                    'amount_cents' => $amountCents,
                    'business_use_percent' => $percent,
                    'full_amount_cents' => $fullAmountCents,
                    'tax_code_id' => $taxCode?->id,
                    'tax_cents' => $taxCents,
                    'tax_override_cents' => $override !== null ? (int) $override : null,
                    'secondary_tax_code_id' => $secondaryTaxCode?->id,
                    'secondary_tax_cents' => $secondaryTaxCents,
                    'secondary_tax_override_cents' => $secondaryOverride !== null ? (int) $secondaryOverride : null,
                    'line_order' => $index,
                    'class_id' => $line['class_id'] ?? null,
                    'location_id' => $line['location_id'] ?? null,
                    'fund_id' => $line['fund_id'] ?? null,
                ]);
            }

            $expense->refresh();
            $expense->recalculateAmount();

            return $expense;
        });
    }
}
