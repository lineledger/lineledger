<?php

namespace App\Services\Banking;

use App\Enums\AccountSubtype;
use App\Models\BankStatementLine;
use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Finds the two legs of an inter-account transfer hiding in the review feed: an
 * outflow on one bank/credit-card account and a matching inflow on another, of
 * equal magnitude, same currency, within a few days. Each leg is paired at most
 * once, closest-dated first ({@see ClosestDatePairs}). Cross-currency movements
 * (unequal magnitudes) and same-account pairs are ignored.
 */
class TransferPairMatcher
{
    private const WINDOW_DAYS = 3;

    /**
     * @return Collection<int, array{out: BankStatementLine, in: BankStatementLine, days: int}>
     */
    public function candidates(Company $company): Collection
    {
        $lines = BankStatementLine::query()
            ->forReview()
            ->withoutPossibleMatches()
            ->whereHas('account', fn ($q) => $q->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::CreditCard->value]))
            ->with('account:id,code,name,currency_code')
            ->orderBy('txn_date')
            ->orderBy('id')
            ->get();

        $outs = $lines->filter(fn (BankStatementLine $l): bool => (int) $l->amount_cents < 0)->values();
        $ins = $lines->filter(fn (BankStatementLine $l): bool => (int) $l->amount_cents > 0)->values();

        // Outflows and inflows by position, which is date order.
        $options = [];

        foreach ($outs as $outKey => $out) {
            foreach ($ins as $inKey => $in) {
                if ($in->account_id === $out->account_id
                    || (int) $in->amount_cents !== -(int) $out->amount_cents
                    || ($in->account->currency_code ?? '') !== ($out->account->currency_code ?? '')) {
                    continue;
                }

                $days = ClosestDatePairs::daysApart(CarbonImmutable::parse($in->txn_date), CarbonImmutable::parse($out->txn_date));

                if ($days <= self::WINDOW_DAYS) {
                    $options[] = [$outKey, $inKey, $days];
                }
            }
        }

        $picked = ClosestDatePairs::pick($options);
        ksort($picked);

        return collect($picked)
            ->map(fn (array $pair, int $outKey): array => ['out' => $outs[$outKey], 'in' => $ins[$pair['right']], 'days' => $pair['days']])
            ->values();
    }
}
