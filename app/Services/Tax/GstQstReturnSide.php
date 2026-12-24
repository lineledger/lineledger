<?php

namespace App\Services\Tax;

use App\Models\TaxReturn;

/**
 * One tax's half of the GST/HST and QST return — the GST/HST (lines 103 to
 * 107) or the QST (lines 203 to 207) — as {@see GstQstReturnCalculator} reads
 * it from the books. Everything is integer cents.
 *
 * `$returns` are the saved tax returns the figures came from. When there are
 * any, the adjustment lines are theirs; when there are none, nothing in the
 * books says what goes on those lines, so the page lets them be typed.
 */
final readonly class GstQstReturnSide
{
    /**
     * @param  int  $collectibleCents  line 103 / 203: tax collected on sales, less credit memos
     * @param  int  $addedToTaxCents  line 104 / 204: adjustments that raise the tax owed
     * @param  int  $creditsCents  line 106 / 206: tax paid on purchases (ITCs / ITRs)
     * @param  int  $addedToCreditsCents  line 107 / 207: adjustments that lower the tax owed
     * @param  list<TaxReturn>  $returns  the saved tax returns behind these figures
     */
    public function __construct(
        public int $collectibleCents,
        public int $addedToTaxCents,
        public int $creditsCents,
        public int $addedToCreditsCents,
        public array $returns = [],
    ) {}

    /**
     * Several agencies' figures as one: all GST and HST is reported together
     * on lines 103 to 107, whichever agency it was recorded under.
     *
     * @param  iterable<self>  $sides
     */
    public static function sum(iterable $sides): self
    {
        $collectible = $addedToTax = $credits = $addedToCredits = 0;
        $returns = [];

        foreach ($sides as $side) {
            $collectible += $side->collectibleCents;
            $addedToTax += $side->addedToTaxCents;
            $credits += $side->creditsCents;
            $addedToCredits += $side->addedToCreditsCents;
            $returns = [...$returns, ...$side->returns];
        }

        return new self($collectible, $addedToTax, $credits, $addedToCredits, $returns);
    }

    /**
     * Whether the adjustment lines come from a saved tax return.
     */
    public function fromSavedReturns(): bool
    {
        return $this->returns !== [];
    }
}
