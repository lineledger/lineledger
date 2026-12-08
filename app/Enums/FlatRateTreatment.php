<?php

namespace App\Enums;

/**
 * How a VAT account line is treated on a day the business is on HMRC's Flat
 * Rate Scheme.
 *
 *  - InScheme: the default. Output VAT from a sales document is replaced by
 *    the flat rate on its VAT-inclusive value; input VAT is not reclaimed.
 *  - Outside: the reviewer ticked it "outside the scheme" on the return — a
 *    sale of capital goods whose VAT was reclaimed (its VAT is due in full),
 *    or a capital purchase of £2,000 or more including VAT (its VAT is
 *    reclaimed).
 *  - OutsideWithOriginal: the void of a transaction that an earlier, filed
 *    return accounted for outside the scheme. It undoes that transaction the
 *    way it was reported — the VAT reclaimed is repaid in full, the VAT paid
 *    in full comes back in full — so it cannot be brought into the scheme.
 *  - AlwaysOutside: output VAT that no sales document stands behind (a manual
 *    journal entry). There is no turnover to apply the flat rate to, so it is
 *    due in full and cannot be brought into the scheme.
 *
 * A line dated on a day off the scheme has no treatment at all.
 */
enum FlatRateTreatment: string
{
    case InScheme = 'in_scheme';
    case Outside = 'outside';
    case OutsideWithOriginal = 'outside_with_original';
    case AlwaysOutside = 'always_outside';

    public function label(): string
    {
        return match ($this) {
            self::InScheme => __('In the scheme'),
            self::Outside, self::OutsideWithOriginal, self::AlwaysOutside => __('Outside the scheme'),
        };
    }

    /**
     * Whether the line is accounted for under the normal VAT rules.
     */
    public function isOutside(): bool
    {
        return $this !== self::InScheme;
    }

    /**
     * Whether the reviewer can move the line into or out of the scheme.
     */
    public function canBeChanged(): bool
    {
        return $this === self::InScheme || $this === self::Outside;
    }

    /**
     * Whether the line takes its whole document outside the scheme: the
     * document's value then leaves flat rate turnover and is reported before
     * VAT, as it would be under the normal rules.
     */
    public function takesDocumentOutside(): bool
    {
        return $this === self::Outside || $this === self::OutsideWithOriginal;
    }

    /**
     * Why the reviewer cannot move the line, or null when they can.
     */
    public function fixedReason(): ?string
    {
        return match ($this) {
            self::AlwaysOutside => __('VAT with no sales document behind it is always outside the scheme.'),
            self::OutsideWithOriginal => __('This is the void of a transaction that a filed return accounted for outside the scheme, so it is outside the scheme too.'),
            default => null,
        };
    }
}
