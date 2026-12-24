<?php

namespace App\Livewire\Concerns;

use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Models\BankStatementLine;
use App\Models\Contact;
use App\Models\Invoice;
use App\Services\Banking\Import\OpenInvoiceMatcher;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Host side of applying money in to a customer's open invoices, shared by the
 * import wizard and the For Review feed: the per-row choice and the "Apply to
 * invoices" dialog (<x-statement-invoices-modal>).
 *
 * The choice is kept on the line (`suggested_invoice_allocations`) as soon as
 * it is made. Nothing posts until the row is confirmed or accepted, when
 * RecordStatementLine checks it again and records the customer payment.
 */
trait AppliesStatementLineInvoices
{
    /** @var array<int, int|string> lineId => '' (no invoice), 'allocations' (what the line holds) or an invoice id just picked */
    public array $lineInvoice = [];

    #[Locked]
    public ?int $applyInvoicesLineId = null;

    #[Locked]
    public int $applyInvoicesTargetCents = 0;

    /** @var array<int, array{invoice_id: int, invoice_no: string, due_date: string, balance: int, apply: string}> */
    public array $applyInvoicesRows = [];

    abstract protected function statementLineForInvoices(int $lineId): ?BankStatementLine;

    /**
     * The lines the page shows that can still be decided.
     *
     * @return Collection<int, BankStatementLine>
     */
    abstract protected function statementLinesForInvoices(): Collection;

    abstract protected function afterLineInvoicesChanged(): void;

    protected function seedLineInvoice(BankStatementLine $line): void
    {
        $this->lineInvoice[$line->id] = $line->suggestedInvoiceAllocations() === [] ? '' : 'allocations';
    }

    /**
     * Open invoices of exactly each line's amount, for the rows with a customer.
     *
     * @return array<int, Collection<int, Invoice>> keyed by line id
     */
    #[Computed]
    public function invoiceCandidates(): array
    {
        $lines = $this->statementLinesForInvoices();

        return app(OpenInvoiceMatcher::class)->forLines(
            $lines,
            $lines->mapWithKeys(fn (BankStatementLine $line): array => [$line->id => $this->lineContactId($line)])->all(),
        );
    }

    /**
     * Open invoices per customer on the page, one grouped query. It decides
     * whether a row offers the dialog.
     *
     * @return array<int, int> contact id => open invoice count
     */
    #[Computed]
    public function openInvoiceCounts(): array
    {
        $contactIds = $this->statementLinesForInvoices()
            ->map(fn (BankStatementLine $line): ?int => $line->isInflow() ? $this->lineContactId($line) : null)
            ->filter()
            ->unique()
            ->values();

        if ($contactIds->isEmpty()) {
            return [];
        }

        return Invoice::query()
            ->openWithBalance()
            ->whereIn('contact_id', $contactIds)
            ->selectRaw('contact_id, COUNT(*) AS n')
            ->groupBy('contact_id')
            ->pluck('n', 'contact_id')
            ->map(fn ($n): int => (int) $n)
            ->all();
    }

    /**
     * Numbers of the invoices the page's lines hold, one query.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function appliedInvoiceNumbers(): array
    {
        $ids = $this->statementLinesForInvoices()
            ->flatMap(fn (BankStatementLine $line): array => array_column($line->suggestedInvoiceAllocations(), 'invoice_id'))
            ->unique()
            ->values();

        return $ids->isEmpty()
            ? []
            : Invoice::query()->whereIn('id', $ids)->pluck('invoice_no', 'id')->map(fn ($no): string => (string) $no)->all();
    }

    /**
     * What the line is set to pay, or null: "Apply to invoice INV-7 (500.00)".
     */
    public function invoiceAllocationLabel(BankStatementLine $line): ?string
    {
        $allocations = $line->suggestedInvoiceAllocations();

        if ($allocations === []) {
            return null;
        }

        $amount = number_format(array_sum(array_column($allocations, 'amount_cents')) / 100, 2);

        return count($allocations) === 1
            ? __('Apply to invoice :no (:amount)', [
                'no' => $this->appliedInvoiceNumbers[$allocations[0]['invoice_id']] ?? '#'.$allocations[0]['invoice_id'],
                'amount' => $amount,
            ])
            : __('Apply to :n invoices (:amount)', ['n' => count($allocations), 'amount' => $amount]);
    }

    /**
     * Candidates for the row's list, without the one the line already holds.
     *
     * @return Collection<int, Invoice>
     */
    public function otherInvoiceCandidates(BankStatementLine $line): Collection
    {
        $held = array_column($line->suggestedInvoiceAllocations(), 'invoice_id');

        return ($this->invoiceCandidates[$line->id] ?? collect())
            ->reject(fn (Invoice $invoice): bool => $held === [(int) $invoice->id])
            ->values();
    }

    public function updatingLineInvoice(mixed $value, int|string|null $key = null): void
    {
        if ($key === null) {
            $this->rememberChangedKeys('lineInvoice', $value);
        }
    }

    public function updatedLineInvoice(mixed $value, int|string|null $key = null): void
    {
        $this->authorizeStatementLineChange();

        foreach ($this->updatedKeys('lineInvoice', $key) as $lineId) {
            $this->applyLineInvoice((int) $lineId, $this->lineInvoice[$lineId] ?? '');
        }
    }

    private function applyLineInvoice(int $lineId, mixed $value): void
    {
        $line = $this->statementLineForInvoices($lineId);

        if ($line === null || $value === 'allocations') {
            return;
        }

        $matcher = app(OpenInvoiceMatcher::class);
        $contactId = $this->lineContactId($line);

        // The id comes from the browser: only an open invoice of the row's own
        // customer, for the whole amount, is taken.
        $invoice = $value === '' || $value === null || $contactId === null
            ? null
            : $matcher->openInvoicesFor($line, $contactId)
                ->first(fn (Invoice $invoice): bool => (int) $invoice->id === (int) $value && $invoice->balanceCents() === (int) $line->amount_cents);

        $line->forceFill(['suggested_invoice_allocations' => $invoice === null ? null : [$matcher->inFull($invoice)]])->save();
        $this->seedLineInvoice($line);
        $this->forgetInvoiceOffers();
    }

    /**
     * The row's customer changed: offer what they owe that fits this line.
     */
    protected function offerInvoicesFor(BankStatementLine $line, ?Contact $contact): void
    {
        $line = $line->fresh() ?? $line;

        $line->forceFill([
            'suggested_invoice_allocations' => $contact === null ? null : app(OpenInvoiceMatcher::class)->allocationFor($line, (int) $contact->id),
        ])->save();

        $this->seedLineInvoice($line);
        $this->forgetInvoiceOffers();
    }

    public function openApplyInvoices(int $lineId): void
    {
        $line = $this->statementLineForInvoices($lineId);
        $contactId = $line !== null ? $this->lineContactId($line) : null;

        if ($line === null) {
            return;
        }

        $invoices = $contactId !== null ? app(OpenInvoiceMatcher::class)->openInvoicesFor($line, $contactId) : collect();

        if ($invoices->isEmpty()) {
            Flux::toast(variant: 'danger', text: $contactId === null
                ? __('Choose the customer first.')
                : __('This customer has no open invoices this transaction can pay.'));

            return;
        }

        // Pre-fill what the line holds, else the oldest invoices first up to
        // the transaction total (the last one in part).
        $held = collect($line->suggestedInvoiceAllocations())->pluck('amount_cents', 'invoice_id');
        $remaining = (int) $line->amount_cents;

        $this->applyInvoicesRows = [];
        foreach ($invoices as $invoice) {
            $balance = $invoice->balanceCents();
            $apply = $held->isNotEmpty() ? (int) ($held[$invoice->id] ?? 0) : min($balance, $remaining);
            $remaining -= $apply;

            $this->applyInvoicesRows[] = [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'due_date' => $invoice->due_date ? CarbonImmutable::parse($invoice->due_date)->toDateString() : '',
                'balance' => $balance,
                'apply' => $apply > 0 ? number_format($apply / 100, 2, '.', '') : '',
            ];
        }

        $this->applyInvoicesLineId = $lineId;
        $this->applyInvoicesTargetCents = (int) $line->amount_cents;
        $this->resetErrorBag('applyInvoicesRows');

        Flux::modal('apply-invoices')->show();
    }

    public function applyInvoicesTotal(): int
    {
        return (int) collect($this->applyInvoicesRows)->sum(fn (array $row): int => Money::tryFromString(trim((string) ($row['apply'] ?? '')))->cents ?? 0);
    }

    #[Requires(null, PermissionAction::Modify)]
    public function saveApplyInvoices(): void
    {
        $line = $this->applyInvoicesLineId !== null ? $this->statementLineForInvoices($this->applyInvoicesLineId) : null;
        $contactId = $line !== null ? $this->lineContactId($line) : null;

        if ($line === null || $contactId === null) {
            $this->cancelApplyInvoices();

            return;
        }

        // Balances are read again: the rows came back from the browser.
        $open = app(OpenInvoiceMatcher::class)->openInvoicesFor($line, $contactId)->keyBy('id');
        $allocations = [];

        foreach ($this->applyInvoicesRows as $row) {
            $cents = Money::tryFromString(trim((string) ($row['apply'] ?? '')))->cents ?? 0;
            $invoice = $open->get((int) ($row['invoice_id'] ?? 0));

            if ($cents <= 0) {
                continue;
            }

            if ($invoice === null || $cents > $invoice->balanceCents()) {
                $this->addError('applyInvoicesRows', __('Invoice :no can’t be paid more than its open balance.', ['no' => $invoice->invoice_no ?? (string) ($row['invoice_no'] ?? '')]));

                return;
            }

            $allocations[(int) $invoice->id] = ['invoice_id' => (int) $invoice->id, 'amount_cents' => $cents];
        }

        $total = array_sum(array_column($allocations, 'amount_cents'));

        if ($total <= 0 || $total > (int) $line->amount_cents) {
            $this->addError('applyInvoicesRows', $total <= 0
                ? __('Apply an amount to at least one invoice.')
                : __('The amounts applied can’t come to more than the transaction.'));

            return;
        }

        $line->forceFill(['suggested_invoice_allocations' => array_values($allocations)])->save();
        $this->seedLineInvoice($line);

        $this->cancelApplyInvoices();
        $this->forgetInvoiceOffers();

        Flux::toast(variant: 'success', text: __('Invoices chosen. Confirm the line to record the payment.'));
    }

    public function cancelApplyInvoices(): void
    {
        $this->applyInvoicesLineId = null;
        $this->applyInvoicesTargetCents = 0;
        $this->applyInvoicesRows = [];
        Flux::modal('apply-invoices')->close();
    }

    private function forgetInvoiceOffers(): void
    {
        unset($this->invoiceCandidates, $this->openInvoiceCounts, $this->appliedInvoiceNumbers);
        $this->afterLineInvoicesChanged();
    }
}
