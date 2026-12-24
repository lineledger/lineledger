<?php

namespace App\Actions\Purchasing;

use App\Enums\BillPaymentStatus;
use App\Enums\BillType;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\DocumentContactGuard;
use App\Services\Posting\DocumentNumberGenerator;
use App\Support\Accounting\PaymentExchangeRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates a bill-payment header and its bill applications.
 * Shared by the Livewire form and the API. Does NOT post — the caller decides
 * whether to hand the result to BillPaymentPoster.
 *
 * Every application is checked before anything is written
 * (BillPaymentPoster::ensureApplicationsPayable()): it must be to a posted bill
 * of this organization, this payee and this payment's kind and currency, for no
 * more than the bill still owes. What the payment doesn't apply stays on account.
 *
 * A payment in a foreign currency may carry fx_rate, the rate the bank used
 * (home units per 1 foreign unit, above zero, at most 8 decimals). It is saved
 * on this payment only, with the home value it gives, and never touches the
 * organization's exchange rates. Sent again on an edit it replaces the saved
 * rate; left out, the saved rate stays, or the poster locks the rate on file
 * for the payment date the first time the payment posts. A rate sent for a
 * home-currency payment is refused ({@see PaymentExchangeRate}).
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:           int
 *   payment_type:         ?string  'vendor'|'reimbursement' (default vendor)
 *   payment_no:           ?string  (null → auto-generated, PAY prefix)
 *   payment_date:         string
 *   paid_from_account_id: int
 *   payment_method_id:    ?int
 *   reference:            ?string
 *   amount_cents:         int
 *   fx_rate:              ?string  (foreign-currency payments only; null → keep or look up)
 *   memo:                 ?string
 *   applications: array<int, array{bill_id: int, amount_cents: int}>
 */
final class SaveBillPayment
{
    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected BillPaymentPoster $poster,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws PostingValidationException
     */
    public function handle(array $data, ?BillPayment $payment = null): BillPayment
    {
        return DB::transaction(function () use ($data, $payment): BillPayment {
            $company = app('current_company');
            $paymentType = isset($data['payment_type'])
                ? BillType::from($data['payment_type'])
                : ($payment?->payment_type ?? BillType::Vendor);

            $header = [
                'contact_id' => $data['contact_id'],
                'payment_date' => CarbonImmutable::parse($data['payment_date'])->toDateString(),
                'paid_from_account_id' => $data['paid_from_account_id'],
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'amount_cents' => (int) $data['amount_cents'],
                'memo' => $data['memo'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // payment too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['payment_no'] ?? null)) {
                $header['payment_no'] = $data['payment_no'];
            }

            $previousBillIds = [];
            $previousContactId = null;
            $existing = $payment && $payment->exists ? $payment : null;
            app(DocumentContactGuard::class)->ensureCanMove($existing, (int) $data['contact_id']);

            // A payment keeps the currency it was created in. A rate sent with it
            // is this payment's own; one already saved stays unless replaced.
            $currencyCode = $existing
                ? $existing->getAttribute('currency_code')
                : $this->resolveCurrencyCode($company, $data);

            // Before anything is written: each application must be to a posted
            // bill of this organization, this payee and this payment's kind and
            // currency, within what it still owes — whatever the form, the batch
            // page, the bank feed or the API sent. An edit keeps the payment's
            // own type.
            $this->poster->ensureApplicationsPayable(
                (int) $company->id,
                (int) $data['contact_id'],
                $currencyCode,
                $existing?->getAttribute('payment_type') ?? $paymentType,
                $data['applications'] ?? [],
                $existing,
            );

            $header += PaymentExchangeRate::columns(
                ! $company->isHomeCurrency($currencyCode),
                $data['fx_rate'] ?? null,
                $existing?->getAttribute('fx_rate'),
                $header['amount_cents'],
            );

            if ($payment && $payment->exists) {
                $previousBillIds = $payment->applications()->pluck('bill_id')->map(fn ($id) => (int) $id)->all();
                $previousContactId = (int) $payment->contact_id;
                $payment->update($header);
            } else {
                $payment = BillPayment::create($header + [
                    'payment_type' => $paymentType,
                    'payment_no' => $data['payment_no']
                        ?? $this->numbers->next($company, BillPayment::class, 'payment_no', 'PAY'),
                    'status' => BillPaymentStatus::Draft,
                    'currency_code' => $currencyCode,
                ]);
            }

            $payment->applications()->delete();
            // Lines are rewritten without touching the header: move its version.
            if (! $payment->wasRecentlyCreated) {
                $payment->bumpRowVersion();
            }

            foreach ($data['applications'] ?? [] as $application) {
                $payment->applications()->create([
                    'bill_id' => $application['bill_id'],
                    'amount_cents' => (int) $application['amount_cents'],
                ]);
            }

            // Remembered so BillPaymentPoster::repost() also recomputes the
            // bills this payment no longer applies to.
            return $payment->fresh(['applications'])
                ->rememberPreviousApplications($previousBillIds, $previousContactId);
        });
    }

    /**
     * The payment's currency: an explicit override, else the vendor's currency.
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
