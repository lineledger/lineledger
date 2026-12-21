<?php

namespace App\Services\Tax;

/**
 * Revenu Québec's GST/HST and QST return (FPZ-500) for a period: what
 * {@see GstQstReturnCalculator} read from the books, and the arithmetic of
 * Part 1, "Detailed GST/HST and QST calculations", of form FPZ-2034.CD-V, as
 * guide FPZ-2034.G-V sets it out
 * (https://www.revenuquebec.ca/en/online-services/forms-and-publications/fpz-2034-g-v/guide-to-detailed-gst/hst-and-qst-calculations-and-the-return-respecting-taxable-real-property-immovables-taxable-carbon-emission-allowances-and-imported-taxable-supplies/):
 *
 *   105 = 103 + 104   108 = 106 + 107   109 = 105 − 108
 *   112 = 110 + 111   113 = 109 − 112
 *
 * and the same for the QST on lines 203 to 213. Lines 113 and 213 are then
 * added, signs included: a positive total is the balance to remit, a negative
 * one the refund claimed.
 *
 * Instalments (110, 210) and rebates (111, 211) are not in the books, and the
 * adjustment lines (104, 107, 204, 207) only are when a tax return is saved for
 * the period; whatever the books don't hold is passed in as typed. Every
 * amount is integer cents. Nothing here writes.
 *
 * Only the regular method: the net tax calculation method for charities and
 * the Quick Method work lines 103 to 108 out differently, and are not done here.
 */
final readonly class GstQstReturn
{
    /** The lines a person may type, when the books don't hold them. */
    public const array TYPED_LINES = [104, 107, 110, 111, 204, 207, 210, 211];

    /** The lines that are worked out from other lines. */
    public const array FORMULAS = [
        105 => '103 + 104', 108 => '106 + 107', 109 => '105 − 108', 112 => '110 + 111', 113 => '109 − 112',
        205 => '203 + 204', 208 => '206 + 207', 209 => '205 − 208', 212 => '210 + 211', 213 => '209 − 212',
    ];

    public function __construct(
        public int $suppliesCents,
        public GstQstReturnSide $gst,
        public GstQstReturnSide $qst,
    ) {}

    /**
     * Whether a line can be typed on this return: instalments and rebates
     * always, an adjustment line only when no saved tax return supplies it.
     */
    public function isTyped(int $line): bool
    {
        if (! in_array($line, self::TYPED_LINES, true)) {
            return false;
        }

        $side = $line < 200 ? $this->gst : $this->qst;

        return ! (in_array($line % 100, [4, 7], true) && $side->fromSavedReturns());
    }

    /**
     * Every line of Part 1, keyed by its number: 101, then 103 to 113 and 203
     * to 213.
     *
     * @param  array<int, int>  $typed  cents typed for {@see TYPED_LINES}; a line the books hold ignores it
     * @return array<int, int>
     */
    public function lines(array $typed = []): array
    {
        $lines = [101 => $this->suppliesCents];

        foreach ([100 => $this->gst, 200 => $this->qst] as $base => $side) {
            $entered = fn (int $line): int => $this->isTyped($line) ? (int) ($typed[$line] ?? 0) : 0;

            $lines[$base + 3] = $side->collectibleCents;
            $lines[$base + 4] = $side->fromSavedReturns() ? $side->addedToTaxCents : $entered($base + 4);
            $lines[$base + 5] = $lines[$base + 3] + $lines[$base + 4];
            $lines[$base + 6] = $side->creditsCents;
            $lines[$base + 7] = $side->fromSavedReturns() ? $side->addedToCreditsCents : $entered($base + 7);
            $lines[$base + 8] = $lines[$base + 6] + $lines[$base + 7];
            $lines[$base + 9] = $lines[$base + 5] - $lines[$base + 8];
            $lines[$base + 10] = $entered($base + 10);
            $lines[$base + 11] = $entered($base + 11);
            $lines[$base + 12] = $lines[$base + 10] + $lines[$base + 11];
            $lines[$base + 13] = $lines[$base + 9] - $lines[$base + 12];
        }

        return $lines;
    }

    /**
     * Line 113 plus line 213, signs included: positive is owed to Revenu
     * Québec, negative is a refund.
     *
     * @param  array<int, int>  $typed
     */
    public function balanceCents(array $typed = []): int
    {
        $lines = $this->lines($typed);

        return $lines[113] + $lines[213];
    }

    /**
     * The FPZ-500's own boxes: the totals carried from Part 1, then the refund
     * claimed or the balance to remit (one of the two is always zero).
     *
     * @param  array<int, int>  $typed
     * @return list<array{box: ?int, key: string, label: string, cents: int}>
     */
    public function boxes(array $typed = []): array
    {
        $lines = $this->lines($typed);
        $balance = $lines[113] + $lines[213];

        return [
            ['box' => 101, 'key' => '101', 'label' => self::boxLabel(101), 'cents' => $lines[101]],
            ...array_map(fn (int $box) => ['box' => $box, 'key' => (string) $box, 'label' => self::boxLabel($box), 'cents' => $lines[$box]], [105, 108, 111, 113, 205, 208, 211, 213]),
            ['box' => null, 'key' => 'refund', 'label' => __('Refund claimed'), 'cents' => max(-$balance, 0)],
            ['box' => null, 'key' => 'remit', 'label' => __('Balance to remit'), 'cents' => max($balance, 0)],
        ];
    }

    /**
     * Lines 111 and 211 can only reduce a positive amount on line 109 or 209
     * (guide FPZ-2034.G-V, section 2.2 and 2.3). The lines whose rebate is
     * more than that.
     *
     * @param  array<int, int>  $typed
     * @return list<int>
     */
    public function rebatesTooLarge(array $typed = []): array
    {
        $lines = $this->lines($typed);

        return array_values(array_filter(
            [111, 211],
            fn (int $line) => $lines[$line] > max($lines[$line - 2], 0),
        ));
    }

    /**
     * The name of a line of Part 1, as the form words it.
     */
    public static function lineLabel(int $line): string
    {
        return match ($line) {
            101 => __('Total value of supplies'),
            103 => __('GST/HST collectible'),
            104 => __('Adjustments to add to the GST/HST collectible'),
            105 => __('GST/HST collectible and adjustments'),
            106 => __('Input tax credits (ITCs)'),
            107 => __('Adjustments to add to the ITCs'),
            108 => __('ITCs and adjustments'),
            109, 209 => __('Net tax'),
            110, 210 => __('Instalments paid'),
            111, 211 => __('Other rebates'),
            112, 212 => __('Instalments and other rebates'),
            113 => __('Net GST/HST'),
            203 => __('QST collectible'),
            204 => __('Adjustments to add to the QST collectible'),
            205 => __('QST collectible and adjustments'),
            206 => __('Input tax refunds (ITRs)'),
            207 => __('Adjustments to add to the ITRs'),
            208 => __('ITRs and adjustments'),
            213 => __('Net QST'),
            default => '',
        };
    }

    /**
     * The name of a box of the FPZ-500 itself.
     */
    public static function boxLabel(int $box): string
    {
        return $box === 101 ? __('Supplies (sales)') : self::lineLabel($box);
    }
}
