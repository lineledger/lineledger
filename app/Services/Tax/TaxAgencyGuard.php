<?php

namespace App\Services\Tax;

use App\Exceptions\Posting\TaxCodeWithoutAgencyException;
use App\Models\TaxCode;
use App\Services\Posting\Concerns\SplitsLineTax;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Refuses a document whose tax has no tax agency to post to. The posters refuse
 * one themselves ({@see SplitsLineTax}); the Save actions ask here first when
 * they edit a posted document, so nothing is written that can't be reposted and
 * the document stays in step with the ledger.
 */
final class TaxAgencyGuard
{
    /**
     * @param  Collection<int, covariant Model>  $lines  of an invoice, sales receipt or credit memo
     *
     * @throws TaxCodeWithoutAgencyException
     */
    public static function ensureSaleTaxCanPost(Collection $lines): void
    {
        foreach (self::taxedCodesWithoutAgency($lines) as $code) {
            throw TaxCodeWithoutAgencyException::onSale($code);
        }
    }

    /**
     * @param  Collection<int, covariant Model>  $lines  of a bill or vendor credit
     *
     * @throws TaxCodeWithoutAgencyException
     */
    public static function ensurePurchaseTaxCanPost(Collection $lines): void
    {
        foreach (self::taxedCodesWithoutAgency($lines) as $code) {
            if ($code->is_recoverable) {
                throw TaxCodeWithoutAgencyException::onPurchase($code);
            }
        }
    }

    /**
     * The codes with no agency that some line carries tax for.
     *
     * @param  Collection<int, covariant Model>  $lines
     * @return list<TaxCode>
     */
    private static function taxedCodesWithoutAgency(Collection $lines): array
    {
        $lines->loadMissing(['taxCode', 'secondaryTaxCode']);

        $codes = [];

        foreach ($lines as $line) {
            foreach (['taxCode' => 'line_tax_cents', 'secondaryTaxCode' => 'secondary_tax_cents'] as $relation => $cents) {
                $code = $line->getRelation($relation);

                if ($code instanceof TaxCode && $code->agency_id === null && (int) $line->getAttribute($cents) !== 0) {
                    $codes[] = $code;
                }
            }
        }

        return $codes;
    }
}
