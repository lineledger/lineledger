<?php

namespace App\Support\Accounting;

use App\Support\Sales\DocumentDiscount;

/**
 * One amount of an order line (its quantity × price, its percentage discount, a tax)
 * as it is taken in parts by the invoices or bills made from the order.
 *
 * Each part is worked out by itself, as on any document. Rounding every part by
 * itself would leave them a cent or more off the order, so a part is held to within a
 * cent of its even share, and the part that completes the line takes what is left:
 * together they come to exactly what the order says. Three at 33.33 with 5% tax
 * (1.6665 each, 5.00 in all) are taxed 1.67, 1.67 and 1.66.
 */
final readonly class AmountShare
{
    /**
     * The most that is put down to rounding. Further off than this, something else
     * changed (a tax rate, the line itself), and the part's own amount stands.
     */
    private const int ROUNDING_CENTS = 3;

    /**
     * @param  int  $whole  the order line's amount
     * @param  int  $taken  what the other invoices or bills took of it
     * @param  ?int  $base  what the whole amount is worked out on: the quantity for the price, the price for a discount, the discounted price for a tax. Null for an amount kept as it is.
     * @param  int  $baseTaken  what the other invoices or bills took of that
     */
    public function __construct(
        private int $whole,
        private int $taken,
        private ?int $base,
        private int $baseTaken,
    ) {}

    /** An amount a saved line keeps, whatever it would round to now. */
    public static function kept(int $cents): self
    {
        return new self($cents, 0, null, 0);
    }

    /**
     * @param  int  $own  the part's amount worked out by itself
     * @param  int  $base  what that was worked out on
     */
    public function cents(int $own, int $base): int
    {
        $sign = $this->whole < 0 ? -1 : 1;
        $left = $sign * ($this->whole - $this->taken);
        $own *= $sign;

        if ($this->base === null || $this->baseTaken + $base === $this->base) {
            $part = max(0, $left);
        } else {
            $soFar = min(abs($this->baseTaken + $base), abs($this->base));
            $even = DocumentDiscount::share($sign * $this->whole, [$soFar, abs($this->base) - $soFar])[0] - $sign * $this->taken;
            $part = max(0, $even - 1, min($left, $even + 1, $own));
        }

        return $sign * (abs($part - $own) <= self::ROUNDING_CENTS ? $part : $own);
    }
}
