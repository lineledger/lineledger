<?php

namespace App\Services\Tax;

/**
 * A VAT return's Flat Rate Scheme calculation, as {@see FlatRateSchemeCalculator}
 * works it out. Everything is integer pence.
 *
 * The period is cut into segments — runs of days on the scheme at one rate, or
 * off it — and each is worked out on its own, as HMRC asks when a rate changes
 * or the business joins or leaves part-way through (VAT Notice 733 §4.12:
 * https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2).
 * Per segment:
 *
 *   from, to                       the days it covers (Y-m-d)
 *   basis_points                   the flat rate, or null for days off the scheme
 *   turnover_cents                 flat rate turnover: in-scheme sales including VAT
 *   flat_rate_vat_cents            turnover × rate, to the nearest penny
 *   vat_charged_cents              output VAT on those sales, which the flat rate replaces
 *   input_vat_not_reclaimed_cents  input VAT the scheme does not let the business reclaim
 *   outside_vat_on_sales_cents     output VAT due in full, under the normal rules
 *   outside_input_vat_cents        input VAT reclaimed, under the normal rules
 *   outside_net_sales_cents        ex-VAT value of the sales under the normal rules
 *   outside_net_purchases_cents    ex-VAT value of the purchases under the normal rules
 *
 * "Under the normal rules" is every line on a day off the scheme, and on a day
 * on it the lines accounted for outside the scheme.
 *
 * The scheme changes the return's net owing by {@see effectOnNetCents()}, and
 * filing posts that change in two legs ({@see postings()}), so the VAT payable
 * account ends the period at what the return says is owed.
 *
 * {@see toArray()} is the record frozen on `tax_returns.flat_rate` at filing —
 * what VAT Notice 733 §7.2 asks a business to keep. It holds no row ids, so
 * the two accounts are not part of it.
 */
final readonly class FlatRateFigures
{
    public const LEG_INCOME = 'income';

    public const LEG_EXPENSE = 'expense';

    private const SEGMENT_AMOUNTS = [
        'turnover_cents',
        'flat_rate_vat_cents',
        'vat_charged_cents',
        'input_vat_not_reclaimed_cents',
        'outside_vat_on_sales_cents',
        'outside_input_vat_cents',
        'outside_net_sales_cents',
        'outside_net_purchases_cents',
    ];

    /**
     * @param  list<array{from: string, to: string, basis_points: ?int, turnover_cents: int, flat_rate_vat_cents: int, vat_charged_cents: int, input_vat_not_reclaimed_cents: int, outside_vat_on_sales_cents: int, outside_input_vat_cents: int, outside_net_sales_cents: int, outside_net_purchases_cents: int}>  $segments
     * @param  ?int  $incomeAccountId  where the flat rate VAT less the VAT charged posts; null on a frozen record
     * @param  ?int  $expenseAccountId  where the input VAT not reclaimed posts; null on a frozen record
     */
    public function __construct(
        public array $segments,
        public ?int $incomeAccountId = null,
        public ?int $expenseAccountId = null,
    ) {}

    /**
     * The segments on the scheme, leaving out the days off it.
     *
     * @return list<array{from: string, to: string, basis_points: int, turnover_cents: int, flat_rate_vat_cents: int, vat_charged_cents: int, input_vat_not_reclaimed_cents: int, outside_vat_on_sales_cents: int, outside_input_vat_cents: int, outside_net_sales_cents: int, outside_net_purchases_cents: int}>
     */
    public function schemeSegments(): array
    {
        return array_values(array_filter($this->segments, fn (array $segment) => $segment['basis_points'] !== null));
    }

    /**
     * Whether part of the period falls on days off the scheme.
     */
    public function coversWholePeriod(): bool
    {
        return count($this->schemeSegments()) === count($this->segments);
    }

    /**
     * Flat rate turnover: the VAT-inclusive value of the sales in the scheme.
     */
    public function turnoverCents(): int
    {
        return $this->sum('turnover_cents');
    }

    /**
     * The flat rate VAT due on that turnover.
     */
    public function flatRateVatCents(): int
    {
        return $this->sum('flat_rate_vat_cents');
    }

    /**
     * The output VAT charged on the sales in the scheme, which the flat rate
     * VAT replaces.
     */
    public function vatChargedCents(): int
    {
        return $this->sum('vat_charged_cents');
    }

    /**
     * Input VAT on purchases in the scheme, which is not reclaimed.
     */
    public function inputVatNotReclaimedCents(): int
    {
        return $this->sum('input_vat_not_reclaimed_cents');
    }

    public function outsideVatOnSalesCents(): int
    {
        return $this->sum('outside_vat_on_sales_cents');
    }

    public function outsideInputVatCents(): int
    {
        return $this->sum('outside_input_vat_cents');
    }

    public function outsideNetSalesCents(): int
    {
        return $this->sum('outside_net_sales_cents');
    }

    public function outsideNetPurchasesCents(): int
    {
        return $this->sum('outside_net_purchases_cents');
    }

    /**
     * What the scheme does to the VAT due on sales (Box 1): the flat rate VAT
     * in place of the VAT charged. Negative when the business keeps part of
     * what it charged.
     */
    public function incomeEffectCents(): int
    {
        return $this->flatRateVatCents() - $this->vatChargedCents();
    }

    /**
     * What the scheme does to the VAT reclaimed (Box 4), as its effect on the
     * net owing: the input VAT that is not reclaimed.
     */
    public function expenseEffectCents(): int
    {
        return $this->inputVatNotReclaimedCents();
    }

    /**
     * The change the scheme makes to the return's net owing.
     */
    public function effectOnNetCents(): int
    {
        return $this->incomeEffectCents() + $this->expenseEffectCents();
    }

    /**
     * Box 6 before the pence are dropped: flat rate turnover including VAT,
     * plus the ex-VAT value of the sales under the normal rules (VAT Notice
     * 700/12 §4.1:
     * https://www.gov.uk/guidance/how-to-fill-in-and-submit-your-vat-return-vat-notice-70012).
     */
    public function salesValueCents(): int
    {
        return $this->turnoverCents() + $this->outsideNetSalesCents();
    }

    /**
     * Box 7 before the pence are dropped: the ex-VAT value of the purchases
     * under the normal rules. Purchases in the scheme are left out.
     */
    public function purchasesValueCents(): int
    {
        return $this->outsideNetPurchasesCents();
    }

    /**
     * The two legs filing posts against the VAT payable account, each by its
     * effect on the net owing — raising it debits the account named here and
     * credits VAT payable, lowering it does the reverse:
     *
     *   income   the flat rate VAT less the VAT charged on sales
     *   expense  the input VAT not reclaimed
     *
     * A leg with nothing to post is left out. Turnover in the accounts is then
     * gross less flat rate VAT, and irrecoverable input VAT is an expense
     * (VAT Notice 733 §7.8; BIM31585:
     * https://www.gov.uk/hmrc-internal-manuals/business-income-manual/bim31585).
     *
     * @return list<array{leg: string, account_id: ?int, effect_cents: int, memo: string}>
     */
    public function postings(): array
    {
        return array_values(array_filter([
            [
                'leg' => self::LEG_INCOME,
                'account_id' => $this->incomeAccountId,
                'effect_cents' => $this->incomeEffectCents(),
                'memo' => 'Flat Rate Scheme — flat rate VAT less VAT charged on sales',
            ],
            [
                'leg' => self::LEG_EXPENSE,
                'account_id' => $this->expenseAccountId,
                'effect_cents' => $this->expenseEffectCents(),
                'memo' => 'Flat Rate Scheme — input VAT not reclaimed',
            ],
        ], fn (array $posting) => $posting['effect_cents'] !== 0));
    }

    /**
     * @return array{segments: list<array<string, int|string|null>>, turnover_cents: int, flat_rate_vat_cents: int, vat_charged_cents: int, input_vat_not_reclaimed_cents: int, outside_vat_on_sales_cents: int, outside_input_vat_cents: int, outside_net_sales_cents: int, outside_net_purchases_cents: int, income_effect_cents: int, expense_effect_cents: int, effect_on_net_cents: int, sales_value_cents: int, purchases_value_cents: int}
     */
    public function toArray(): array
    {
        return [
            'segments' => $this->segments,
            'turnover_cents' => $this->turnoverCents(),
            'flat_rate_vat_cents' => $this->flatRateVatCents(),
            'vat_charged_cents' => $this->vatChargedCents(),
            'input_vat_not_reclaimed_cents' => $this->inputVatNotReclaimedCents(),
            'outside_vat_on_sales_cents' => $this->outsideVatOnSalesCents(),
            'outside_input_vat_cents' => $this->outsideInputVatCents(),
            'outside_net_sales_cents' => $this->outsideNetSalesCents(),
            'outside_net_purchases_cents' => $this->outsideNetPurchasesCents(),
            'income_effect_cents' => $this->incomeEffectCents(),
            'expense_effect_cents' => $this->expenseEffectCents(),
            'effect_on_net_cents' => $this->effectOnNetCents(),
            'sales_value_cents' => $this->salesValueCents(),
            'purchases_value_cents' => $this->purchasesValueCents(),
        ];
    }

    /**
     * Rebuild the figures from a frozen record. Only the segments are read;
     * every total is derived from them again.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, ?int $incomeAccountId = null, ?int $expenseAccountId = null): self
    {
        $segments = [];

        foreach (is_array($data['segments'] ?? null) ? $data['segments'] : [] as $segment) {
            if (! is_array($segment)) {
                continue;
            }

            $row = [
                'from' => (string) ($segment['from'] ?? ''),
                'to' => (string) ($segment['to'] ?? ''),
                'basis_points' => isset($segment['basis_points']) ? (int) $segment['basis_points'] : null,
            ];

            foreach (self::SEGMENT_AMOUNTS as $key) {
                $row[$key] = (int) ($segment[$key] ?? 0);
            }

            $segments[] = $row;
        }

        return new self($segments, $incomeAccountId, $expenseAccountId);
    }

    private function sum(string $key): int
    {
        return array_sum(array_column($this->segments, $key));
    }
}
