<?php

namespace App\Support\Mcp;

use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The one-line description of a VAT agency's place on HMRC's Flat Rate Scheme
 * that the MCP listings print: whether it is on the scheme today, the flat
 * rate in force, and any change already dated.
 *
 * The company profile and the tax-codes listing both carry it. Kept in one
 * place so the two can't describe the same VAT registration differently.
 */
final class FlatRateSchemeNote
{
    public static function for(FlatRateScheme $scheme, CarbonInterface $today): string
    {
        $day = $today->toDateString();
        $rate = $scheme->rateOn($day);
        $joined = self::date($scheme->joinedOn());

        if ($rate === null && $day < $scheme->joinedOn()) {
            $first = FlatRateScheme::percent($scheme->rates[0]['basis_points']);

            return "VAT Flat Rate Scheme: joins on {$joined} at {$first}%; under the normal VAT rules until then.";
        }

        if ($rate === null) {
            $last = FlatRateScheme::percent($scheme->rates[count($scheme->rates) - 1]['basis_points']);
            $left = self::date((string) $scheme->leftOn);

            return "VAT Flat Rate Scheme: left; back under the normal VAT rules since {$left}. "
                ."Was on the scheme from {$joined}, last at {$last}%.";
        }

        $percent = FlatRateScheme::percent($rate);
        $changes = [];

        foreach ($scheme->rates as $row) {
            if ($row['from'] > $day) {
                $changes[] = FlatRateScheme::percent($row['basis_points']).'% from '.self::date($row['from']);
            }
        }

        if ($scheme->leftOn !== null) {
            $changes[] = 'back under the normal VAT rules from '.self::date($scheme->leftOn);
        }

        return "VAT Flat Rate Scheme: on the scheme at {$percent}% today (since {$joined})"
            .($changes === [] ? '' : '; '.implode('; ', $changes))
            .'.';
    }

    private static function date(string $date): string
    {
        return CarbonImmutable::parse($date)->toFormattedDateString();
    }
}
