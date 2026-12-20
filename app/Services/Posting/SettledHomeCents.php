<?php

namespace App\Services\Posting;

use App\Support\Currency;
use stdClass;

/**
 * What a foreign-currency payment takes off the receivable or payable for an
 * invoice or bill it pays, in home cents.
 *
 * The document put one converted total on its control account. Each payment
 * clears what the document's payments come to so far, itself included, at the
 * document's rate, less what the others have cleared, as {@see RefundedCredit}
 * does for a credit memo's refunds. A document paid in parts then rounds once,
 * not once per part, and the payment that settles it leaves the account at zero
 * in both currencies, whichever order the payments are posted, voided or saved
 * again in. The poster books the difference from the money that moved as a
 * realized exchange gain or loss.
 */
final class SettledHomeCents
{
    /** @var array<int, array{foreign: int, home: int}> what the payments counted so far come to, by document id */
    private array $settled = [];

    /**
     * @param  iterable<stdClass>  $others  the documents' other posted payments: document_id, amount_cents, home_amount_cents
     */
    public function __construct(private readonly iterable $others) {}

    /**
     * The home cents one application clears, to be asked once per application.
     */
    public function clear(int $documentId, string $documentRate, int $foreignCents): int
    {
        $settled = $this->settled[$documentId] ?? $this->byOthers($documentId, $documentRate);

        $foreign = $settled['foreign'] + $foreignCents;
        $cleared = Currency::toHomeCents($foreign, $documentRate) - $settled['home'];

        $this->settled[$documentId] = ['foreign' => $foreign, 'home' => $settled['home'] + $cleared];

        return $cleared;
    }

    /**
     * @return array{foreign: int, home: int}
     */
    private function byOthers(int $documentId, string $documentRate): array
    {
        $foreign = 0;
        $home = 0;

        foreach ($this->others as $other) {
            if ((int) $other->document_id !== $documentId) {
                continue;
            }

            $foreign += (int) $other->amount_cents;
            // Posted before the home amount was kept: it cleared the applied
            // amount at the document's rate, rounded by itself.
            $home += $other->home_amount_cents === null
                ? Currency::toHomeCents((int) $other->amount_cents, $documentRate)
                : (int) $other->home_amount_cents;
        }

        return ['foreign' => $foreign, 'home' => $home];
    }
}
