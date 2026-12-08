<?php

namespace App\Actions\MasterData;

use App\Actions\Accounting\SaveAccount;
use App\Enums\AccountSubtype;
use App\Enums\JurisdictionCapability;
use App\Models\Account;
use App\Models\TaxAgency;
use App\Support\Accounting\ControlAccountRoles;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates a tax agency. Shared by the Livewire tax-codes page and
 * the API.
 *
 * Expected $data shape:
 *   name:                 string
 *   registration_number:  ?string
 *   payable_account_id:   ?int     (omit to auto-create a Tax Payable account)
 *   payable_account_name: ?string  (name for the auto-created account; defaults
 *                                   to "<name> Payable")
 *   is_active:            ?bool
 *   flat_rate_scheme:     ?array{rates: list<array{from: string, basis_points: int}>, left_on?: ?string}
 *                                  (HMRC's Flat Rate Scheme; null turns it off)
 *   flat_rate_income_account_id:  ?int  (blank keeps the current account, or
 *   flat_rate_expense_account_id: ?int   creates one when there is none)
 *
 * When a new agency is saved without a payable account, one is created for it:
 * a Tax Payable account named after the authority, numbered into the 22xx
 * liability band. This keeps the common "add a new tax authority" flow on a
 * single screen instead of forcing a detour to the Chart of Accounts. Updating
 * an existing agency never auto-creates — its account is left as-is unless an
 * explicit id is supplied.
 *
 * The Flat Rate Scheme (VAT Notice 733:
 * https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2)
 * is only for an organization that files a UK VAT return. Its three keys are
 * each optional: leave one out and what is saved stays as it is. The rules:
 *   - at least one rate, each from its own date (`Y-m-d`), above 0% and below
 *     100% in whole basis points (16.5% is 1650); they are stored oldest first;
 *   - `left_on`, the first day back under the normal VAT rules, falls after
 *     the last rate's date;
 *   - each account is this organization's, is in its home currency, is not an
 *     accounts receivable or payable control account, and is not the agency's
 *     payable account — whichever of the two is being changed.
 * While the scheme is on, both accounts are always set: a blank one keeps the
 * agency's current account, and when it has none a "Flat Rate Scheme VAT
 * Adjustment" income account or an "Irrecoverable VAT" expense account is
 * found or created. Income, so turnover in the accounts reads net of flat rate
 * VAT (VAT Notice 733 §7.8; BIM31585:
 * https://www.gov.uk/hmrc-internal-manuals/business-income-manual/bim31585).
 */
final class SaveTaxAgency
{
    public const FLAT_RATE_INCOME_ACCOUNT_NAME = 'Flat Rate Scheme VAT Adjustment';

    public const FLAT_RATE_EXPENSE_ACCOUNT_NAME = 'Irrecoverable VAT';

    private const FLAT_RATE_ACCOUNT_COLUMNS = ['flat_rate_income_account_id', 'flat_rate_expense_account_id'];

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?TaxAgency $agency = null): TaxAgency
    {
        return DB::transaction(function () use ($data, $agency): TaxAgency {
            $registration = isset($data['registration_number']) ? trim((string) $data['registration_number']) : '';

            $attributes = [
                'name' => $data['name'],
                'registration_number' => $registration !== '' ? $registration : null,
            ];

            if (array_key_exists('is_active', $data)) {
                $attributes['is_active'] = (bool) $data['is_active'];
            }

            if ($agency && $agency->exists) {
                // Only move the agency to a different account when one is supplied;
                // a blank id on update leaves the existing account untouched.
                if (! empty($data['payable_account_id'])) {
                    $attributes['payable_account_id'] = $data['payable_account_id'];
                }

                $attributes += $this->flatRateAttributes(
                    $data,
                    $agency,
                    (int) ($attributes['payable_account_id'] ?? $agency->payable_account_id),
                );

                $this->guardPayableAgainstFlatRateAccounts($attributes, $agency);

                $agency->update($attributes);

                return $agency;
            }

            // Checked before any account is created for the new agency, so a
            // chosen payable account can be told apart from the scheme's.
            $flatRate = $this->flatRateAttributes($data, null, (int) ($data['payable_account_id'] ?? 0));

            $attributes['payable_account_id'] = ! empty($data['payable_account_id'])
                ? $data['payable_account_id']
                : $this->createPayableAccount(
                    $data['payable_account_name'] ?? null,
                    (string) $data['name'],
                )->id;

            $this->guardPayableAgainstFlatRateAccounts($attributes + $flatRate, new TaxAgency);

            return TaxAgency::create($attributes + $flatRate + [
                'is_active' => $data['is_active'] ?? true,
            ]);
        });
    }

    /**
     * Check the Flat Rate Scheme keys and turn them into the columns to save.
     * A key left out of $data leaves its column alone; with none of the three
     * present nothing changes and nothing is checked.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function flatRateAttributes(array $data, ?TaxAgency $agency, int $payableAccountId): array
    {
        $given = array_intersect_key($data, array_flip(['flat_rate_scheme', ...self::FLAT_RATE_ACCOUNT_COLUMNS]));

        if ($given === []) {
            return [];
        }

        if (! app('current_company')->supports(JurisdictionCapability::VatReturn)) {
            // Blank keys from a shared form are harmless; anything else is refused.
            if (array_filter($given) !== []) {
                throw ValidationException::withMessages([
                    'flat_rate_scheme' => __('The Flat Rate Scheme is only for organizations that file a UK VAT return.'),
                ]);
            }

            return [];
        }

        $attributes = [];
        $errors = [];

        if (array_key_exists('flat_rate_scheme', $data)) {
            [$attributes['flat_rate_scheme'], $errors] = empty($data['flat_rate_scheme'])
                ? [null, []]
                : $this->normalizeFlatRateScheme($data['flat_rate_scheme']);
        }

        $onScheme = array_key_exists('flat_rate_scheme', $attributes)
            ? ! empty($data['flat_rate_scheme'])
            : $agency?->flatRateScheme() !== null;

        $controlAccounts = ControlAccountRoles::map();
        $missing = [];

        foreach (self::FLAT_RATE_ACCOUNT_COLUMNS as $column) {
            $accountId = (int) ($data[$column] ?? 0);

            if ($accountId !== 0) {
                $error = $this->flatRateAccountError($accountId, $payableAccountId, $controlAccounts);

                if ($error !== null) {
                    $errors[$column] = $error;
                } else {
                    $attributes[$column] = $accountId;
                }
            } elseif ($onScheme && ! $agency?->getAttribute($column)) {
                $missing[] = $column;
            } elseif (! $onScheme && array_key_exists($column, $data)) {
                // Off the scheme, a blank account is simply cleared.
                $attributes[$column] = null;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($missing as $column) {
            $attributes[$column] = $this->flatRateAccount($column)->id;
        }

        return $attributes;
    }

    /**
     * Filing posts the scheme's effect between the payable account and the
     * scheme's two accounts, so they can never be the same account — the
     * entry would be a wash and the payable account would not end the period
     * at the return's net owing. {@see flatRateAccountError()} checks a scheme
     * account sent in this call; this checks what the agency will hold once
     * the call is saved, so moving the payable account onto a stored scheme
     * account, or turning the scheme back on over one, is refused too.
     *
     * @param  array<string, mixed>  $attributes  the columns about to be saved
     */
    private function guardPayableAgainstFlatRateAccounts(array $attributes, TaxAgency $agency): void
    {
        $final = fn (string $column): mixed => array_key_exists($column, $attributes)
            ? $attributes[$column]
            : $agency->getAttribute($column);

        if (FlatRateScheme::fromArray($final('flat_rate_scheme')) === null) {
            return;
        }

        $payableAccountId = (int) $final('payable_account_id');
        $payableChanged = array_key_exists('payable_account_id', $attributes)
            && (int) $attributes['payable_account_id'] !== (int) $agency->payable_account_id;
        $errors = [];

        foreach (self::FLAT_RATE_ACCOUNT_COLUMNS as $column) {
            if ($payableAccountId !== 0 && (int) $final($column) === $payableAccountId) {
                // Reported at the field the caller changed.
                $key = $payableChanged && ! array_key_exists($column, $attributes) ? 'payable_account_id' : $column;
                $errors[$key] = __('A Flat Rate Scheme account can’t be the agency’s payable account.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Check the scheme's rates and leaving date, and put the rates in date
     * order. Returns the shape to store beside the problems found, keyed the
     * way a validator would key them; the shape is only good when there are
     * none.
     *
     * @return array{0: ?array{rates: list<array{from: string, basis_points: int}>, left_on: ?string}, 1: array<string, mixed>}
     */
    private function normalizeFlatRateScheme(mixed $input): array
    {
        $rows = is_array($input) ? ($input['rates'] ?? null) : null;

        if (! is_array($input) || ! is_array($rows) || $rows === []) {
            return [null, ['flat_rate_scheme.rates' => __('Add at least one flat rate.')]];
        }

        $rates = [];
        $errors = [];

        foreach (array_values($rows) as $i => $row) {
            $from = $this->dateString(is_array($row) ? ($row['from'] ?? null) : null);
            $basisPoints = is_array($row) ? ($row['basis_points'] ?? null) : null;
            $isWhole = is_int($basisPoints) || (is_string($basisPoints) && ctype_digit($basisPoints));

            if ($from === null) {
                $errors["flat_rate_scheme.rates.{$i}.from"] = __('Enter the date this flat rate starts.');
            } elseif (isset($rates[$from])) {
                $errors["flat_rate_scheme.rates.{$i}.from"] = __('Each flat rate needs its own start date.');
            }

            if (! $isWhole || (int) $basisPoints <= 0 || (int) $basisPoints >= 10000) {
                $errors["flat_rate_scheme.rates.{$i}.basis_points"] = __('Enter a flat rate above 0% and below 100%.');
            }

            if ($from !== null) {
                $rates[$from] = ['from' => $from, 'basis_points' => (int) $basisPoints];
            }
        }

        ksort($rates);
        $rates = array_values($rates);

        $left = $input['left_on'] ?? null;
        $leftOn = $this->dateString($left);

        if ($left !== null && $left !== '' && $leftOn === null) {
            $errors['flat_rate_scheme.left_on'] = __('Enter the date you left the scheme.');
        } elseif ($leftOn !== null && $rates !== [] && $leftOn <= $rates[count($rates) - 1]['from']) {
            $errors['flat_rate_scheme.left_on'] = __('The date you left the scheme must be after the last flat rate starts.');
        }

        return [['rates' => $rates, 'left_on' => $leftOn], $errors];
    }

    /**
     * A calendar date as `Y-m-d`, or null when the value is not one. Stricter
     * than {@see FlatRateScheme::dateString()}: only the stored format passes.
     */
    private function dateString(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? trim($value) : null;
    }

    /**
     * Why an account can't be one of the scheme's two, or null when it can.
     * A control account carries a customer or vendor sub-ledger the filing
     * entry can't name, the payable account is the other side of it, and a
     * foreign-currency account needs a rate and a foreign amount on every
     * line — the filing entry is in the home currency only, so revaluation
     * would book the amount away as an unrealized loss.
     *
     * @param  array<int, string>  $controlAccounts
     */
    private function flatRateAccountError(int $accountId, int $payableAccountId, array $controlAccounts): ?string
    {
        $account = Account::query()->whereKey($accountId)->first();

        if ($account === null) {
            return __('Choose an account.');
        }

        if (isset($controlAccounts[$accountId])) {
            return __('A Flat Rate Scheme account can’t be accounts receivable or payable.');
        }

        if (! app('current_company')->isHomeCurrency($account->currency_code)) {
            return __('A Flat Rate Scheme account can’t be a foreign-currency account.');
        }

        if ($accountId === $payableAccountId) {
            return __('A Flat Rate Scheme account can’t be the agency’s payable account.');
        }

        return null;
    }

    /**
     * The account the scheme posts to when none was chosen: the one already in
     * the chart under its standard name, or a new one.
     */
    private function flatRateAccount(string $column): Account
    {
        [$name, $subtype, $ranges] = $column === 'flat_rate_income_account_id'
            ? [self::FLAT_RATE_INCOME_ACCOUNT_NAME, AccountSubtype::Income, [[4010, 4090, 10], [4011, 4099, 1]]]
            : [self::FLAT_RATE_EXPENSE_ACCOUNT_NAME, AccountSubtype::Expense, [[6110, 6190, 10], [6111, 6199, 1]]];

        $existing = Account::query()
            ->where('name', $name)
            ->where('subtype', $subtype->value)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        return $existing ?? app(SaveAccount::class)->handle([
            'code' => $this->nextFreeCode($ranges, (int) $ranges[0][0] - 10),
            'name' => $name,
            'subtype' => $subtype->value,
            'is_active' => true,
        ]);
    }

    /**
     * Create the Tax Payable account that backs a new agency, named after the
     * authority and numbered into the next free 22xx liability code.
     */
    private function createPayableAccount(?string $accountName, string $agencyName): Account
    {
        $name = $accountName !== null && trim($accountName) !== ''
            ? trim($accountName)
            : $agencyName.' Payable';

        return app(SaveAccount::class)->handle([
            'code' => $this->nextTaxPayableCode(),
            'name' => $name,
            'subtype' => AccountSubtype::TaxPayable->value,
            'is_active' => true,
        ]);
    }

    /**
     * The first unused account code in the tax-payable band: 2210, 2220 … 2290
     * (2200 is the seeded GST/HST / Sales Tax account), then 2211 … 2299, and as
     * a last resort one past the company's highest numeric code. Codes are unique
     * per company, so this is read under the active company scope.
     */
    private function nextTaxPayableCode(): string
    {
        return $this->nextFreeCode([[2210, 2290, 10], [2211, 2299, 1]], 2200);
    }

    /**
     * The first unused account code in the given ranges, tried in order, and
     * as a last resort one past the company's highest numeric code ($floor
     * when it has none).
     *
     * @param  list<array{0: int, 1: int, 2: int}>  $ranges  [first, last, step]
     */
    private function nextFreeCode(array $ranges, int $floor): string
    {
        // A deleted or merged-away account keeps its code, and codes are
        // unique per company whatever `deleted_at` says, so those count too.
        $used = Account::withTrashed()->pluck('code')->all();
        $used = array_flip($used);

        foreach ($ranges as [$first, $last, $step]) {
            for ($code = $first; $code <= $last; $code += $step) {
                if (! isset($used[(string) $code])) {
                    return (string) $code;
                }
            }
        }

        $numeric = array_filter(array_keys($used), 'is_numeric');

        return (string) (($numeric === [] ? $floor : max(array_map('intval', $numeric))) + 1);
    }
}
