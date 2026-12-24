<?php

namespace App\Mcp\Tools\Write;

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Sales\SaveInvoice;
use App\Enums\Activity;
use App\Enums\McpProposalStatus;
use App\Enums\PermissionAction;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Mcp\Concerns\ProposesWrites;
use App\Models\Bill;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\McpWriteProposal;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Commits a previously staged write proposal by its token. Re-validates the
 * proposal, then replays its payload through the SAME framework-agnostic Save
 * action (and matching Poster for "post" variants) the LineLedger UI uses — so
 * the lock-date check and the audit trail apply automatically.
 *
 * The whole confirmation (reading the proposal under a row lock, the action, the
 * poster and the status flip to confirmed) runs inside ONE database transaction, so a posting failure (e.g. a locked period) rolls back the
 * draft too: the proposal is never a partial write. Confirming an already-confirmed
 * proposal is an idempotent no-op that returns the prior result, also when two
 * confirmations arrive at once. Only whoever proposed a write can confirm it.
 */
class ConfirmProposalTool extends Tool
{
    use ProposesWrites;

    protected string $title = 'Confirm Proposal';

    protected string $description = 'Commit a staged write proposal by its token (returned by a propose-* tool). This is the only tool that actually writes to the ledger. It re-validates the proposal and runs it through the real save + post pipeline. Confirming the same token twice is safe — the second call is a no-op that returns the original result. Only the connection that proposed a write can confirm it: the same API key, or the same signed-in person. Provide the "token" you were given.';

    public function handle(Request $request): Response
    {
        $token = (string) $request->get('token', '');

        // Everything from reading the proposal to marking it confirmed holds its row
        // lock, so a second confirmation waits, then finds it already confirmed.
        try {
            return DB::transaction(fn (): Response => $this->confirm($token));
        } catch (PeriodLockedException $e) {
            return Response::error('The books are locked for that date, so the proposal could not be posted. Nothing was written. '.$e->getMessage());
        } catch (UnbalancedJournalException $e) {
            return Response::error('The entry did not balance and was not posted. Nothing was written. '.$e->getMessage());
        } catch (Throwable $e) {
            return Response::error('The proposal could not be committed and nothing was written: '.$e->getMessage());
        }
    }

    /**
     * Check the proposal and commit it. A refusal returned here has written no
     * document; a failure throws, which rolls back everything and leaves the
     * proposal pending.
     */
    private function confirm(string $token): Response
    {
        // Someone else's proposal is answered like one that doesn't exist, whatever
        // its status.
        $proposal = $this->lockOwnProposal($token);

        if ($proposal === null) {
            return Response::error('No proposal was found for that token in this organization. Only the API key or the person that proposed a write can confirm it. Propose the write again to get a fresh token.');
        }

        // Idempotent replay: an already-committed proposal returns its prior result
        // and posts nothing. This is checked before the opt-in/RBAC gates so a replay
        // is always a clean no-op.
        if ($proposal->status === McpProposalStatus::Confirmed) {
            return Response::text($this->confirmedSummary($proposal, replay: true));
        }

        if ($proposal->status === McpProposalStatus::Rejected) {
            return Response::error('This proposal was rejected and cannot be confirmed.');
        }

        if ($proposal->isExpired()) {
            $proposal->forceFill(['status' => McpProposalStatus::Expired])->save();

            return Response::error('This proposal has expired. Propose the write again to get a fresh token.');
        }

        // Re-apply the doubly-opt-in and the RBAC gates the originating tool applied,
        // keyed off the proposal's tool type.
        if ($denied = $this->requireAgenticWritesEnabled()) {
            return $denied;
        }
        // Roles may have changed since the proposal was staged.
        [$ability, $activity] = $this->gatesFor($proposal->tool);
        if ($denied = $this->requireAbility($ability)) {
            return $denied;
        }
        if ($denied = $this->requirePermission($activity, PermissionAction::Create)) {
            return $denied;
        }

        // Re-validate the system/control-account boundary at commit time, in case the
        // chart changed since the proposal was staged.
        if ($denied = $this->revalidateAccounts($proposal)) {
            return $denied;
        }
        if ($denied = $this->revalidateContact($proposal)) {
            return $denied;
        }

        $payload = Arr::except($proposal->payload, ['_post', '_total_cents', '_currency']);
        $post = (bool) ($proposal->payload['_post'] ?? true);
        $approved = [
            'total_cents' => isset($proposal->payload['_total_cents']) ? (int) $proposal->payload['_total_cents'] : null,
            'currency' => isset($proposal->payload['_currency']) ? (string) $proposal->payload['_currency'] : null,
        ];

        $journalEntry = $this->commit($proposal->tool, $payload, $post, $approved);

        $proposal->forceFill([
            'status' => McpProposalStatus::Confirmed,
            'confirmed_journal_entry_id' => $journalEntry?->id,
        ])->save();

        return Response::text($this->confirmedSummary($proposal, replay: false));
    }

    /**
     * Run the matching Save action and, for a "post" variant, the matching Poster,
     * returning the posted JournalEntry (or null for a draft-only commit).
     *
     * @param  array<string, mixed>  $payload
     * @param  array{total_cents: ?int, currency: ?string}  $approved  what an invoice or bill was previewed with
     */
    private function commit(string $tool, array $payload, bool $post, array $approved): ?JournalEntry
    {
        return match ($tool) {
            'invoice' => $this->commitInvoice($payload, $post, $approved),
            'bill' => $this->commitBill($payload, $post, $approved),
            'journal_entry', 'expense' => $this->commitJournalEntry($payload, $post),
            default => throw new \RuntimeException("Unknown proposal type [{$tool}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{total_cents: ?int, currency: ?string}  $approved
     */
    private function commitInvoice(array $payload, bool $post, array $approved): ?JournalEntry
    {
        /** @var Invoice $invoice */
        $invoice = app(SaveInvoice::class)->handle($payload);
        $this->assertApproved((int) $invoice->total_cents, $invoice->getAttribute('currency_code'), $approved);

        return $post ? app(InvoicePoster::class)->post($invoice) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{total_cents: ?int, currency: ?string}  $approved
     */
    private function commitBill(array $payload, bool $post, array $approved): ?JournalEntry
    {
        /** @var Bill $bill */
        $bill = app(SaveBill::class)->handle($payload);
        $this->assertApproved((int) $bill->total_cents, $bill->getAttribute('currency_code'), $approved);

        return $post ? app(BillPoster::class)->post($bill) : null;
    }

    /**
     * Only what the preview showed may be committed: the contact's currency or a tax
     * rate changed since would make it another amount of money. Null on a proposal
     * staged before 1.6.0, whose preview showed neither. Throwing rolls the document back.
     *
     * @param  array{total_cents: ?int, currency: ?string}  $approved
     */
    private function assertApproved(int $totalCents, ?string $currency, array $approved): void
    {
        if ($approved['currency'] !== null && $this->currencyCode($currency) !== $approved['currency']) {
            throw new \RuntimeException(
                "it would now be in {$this->currencyCode($currency)}, not in {$approved['currency']} as in the preview. Propose it again to see the new amounts."
            );
        }

        if ($approved['total_cents'] !== null && $totalCents !== $approved['total_cents']) {
            throw new \RuntimeException(
                'it now comes to '.$this->moneyIn($totalCents, $currency).', not the '.$this->moneyIn($approved['total_cents'], $currency)
                .' in the preview. Propose it again to see the new amounts.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function commitJournalEntry(array $payload, bool $post): ?JournalEntry
    {
        $entry = app(SaveJournalEntry::class)->handle($payload);

        // A draft-only commit returns null so confirmed_journal_entry_id stays empty
        // (it records a POSTED entry); the draft itself is still persisted.
        return $post ? app(JournalPoster::class)->post($entry) : null;
    }

    /**
     * The ability + activity gate the originating propose tool applied, by tool type.
     *
     * @return array{0: string, 1: Activity}
     */
    private function gatesFor(string $tool): array
    {
        return match ($tool) {
            'invoice' => ['invoices:write', Activity::Invoices],
            'bill' => ['bills:write', Activity::Bills],
            'expense' => ['journal-entries:write', Activity::Expenses],
            default => ['journal-entries:write', Activity::Journal],
        };
    }

    /**
     * Re-run the system/control-account rejection against the stored payload lines,
     * and for an expense, the check on the account it is paid from (the credited line).
     */
    private function revalidateAccounts(McpWriteProposal $proposal): ?Response
    {
        $accounts = [];
        $paidFrom = null;

        foreach (array_values((array) ($proposal->payload['lines'] ?? [])) as $i => $line) {
            $accounts[$i + 1] = isset($line['account_id'])
                ? $this->resolveAccount((int) $line['account_id'])
                : null;

            if ((int) ($line['credit_cents'] ?? 0) > 0) {
                $paidFrom = $accounts[$i + 1];
            }
        }

        if ($accounts === []) {
            return null;
        }

        return $this->rejectSystemAccounts($accounts)
            ?? ($proposal->tool === 'expense' ? $this->rejectIneligiblePaidFrom($paidFrom) : null);
    }

    /**
     * The customer or vendor may have stopped being one, or been deleted, since the
     * proposal was staged.
     */
    private function revalidateContact(McpWriteProposal $proposal): ?Response
    {
        $role = match ($proposal->tool) {
            'invoice' => 'customer',
            'bill' => 'vendor',
            default => null,
        };

        if ($role === null) {
            return null;
        }

        $contact = Contact::query()->find((int) ($proposal->payload['contact_id'] ?? 0));

        return match (true) {
            $contact === null => Response::error("The {$role} on this proposal no longer exists. Nothing was written."),
            ! $contact->getAttribute("is_{$role}") => Response::error("\"{$contact->display_name}\" is no longer a {$role}. Nothing was written."),
            default => null,
        };
    }

    private function confirmedSummary(McpWriteProposal $proposal, bool $replay): string
    {
        $prefix = $replay
            ? 'This proposal was already confirmed; no changes were made.'
            : 'Confirmed.';

        $lines = [$prefix, '', $proposal->preview];

        if ($proposal->confirmed_journal_entry_id !== null) {
            $entry = JournalEntry::query()->find($proposal->confirmed_journal_entry_id);
            $lines[] = '';
            $lines[] = $entry !== null
                ? "Posted to the ledger as journal entry {$entry->entry_no}."
                : 'Posted to the ledger.';
        } else {
            $lines[] = '';
            $lines[] = 'Saved as a draft (not posted).';
        }

        return implode("\n", $lines);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'token' => $schema->string()->description('The proposal token returned by a propose-* tool.'),
        ];
    }
}
