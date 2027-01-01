<?php

use App\Livewire\Concerns\FiltersByFiscalYear;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\PayrollCheque;
use App\Support\Access\CurrentViewer;
use App\Support\Contacts\ContactLinkResolver;
use App\Support\Search\DocumentSearchFields;
use App\Support\Search\SearchTerms;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Cheques')] class extends Component {
    use FiltersByFiscalYear;
    use WithPagination;

    public Company $company;

    #[Url(as: 'q')]
    public string $search = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->initFiscalYear();
    }

    /**
     * Whether payroll cheques are listed: a payroll cheque is an employee's net
     * pay, so only for someone who can open pay runs (PayrollDetail).
     */
    #[Computed]
    public function showsPayroll(): bool
    {
        return $this->company->usesPayroll() && CurrentViewer::permissions($this->company)->seesPayrollDetail();
    }

    #[Computed]
    public function allCheques(): LengthAwarePaginator
    {
        // payee_url is the linked contact's home page (statement / employee
        // editor / all-time transactions), or null when the cheque was written
        // to a free-text name or the viewer cannot reach that page's section.
        $resolver = app(ContactLinkResolver::class);
        $viewer = Auth::user();

        $expense = Cheque::query()
            ->with('bankAccount', 'payee')
            ->tap(fn ($q) => SearchTerms::parse($this->search)->apply($q, DocumentSearchFields::cheques()))
            ->tap($this->inFiscalYear('cheque_date'))
            ->get()
            ->map(fn ($c) => [
                'sort_key' => $c->cheque_date->toDateString().'_'.str_pad((string) $c->id, 10, '0', STR_PAD_LEFT),
                'type' => 'expense',
                'cheque_no' => $c->cheque_no,
                'cheque_date' => $c->cheque_date->toDateString(),
                'payee_name' => $c->payee_name,
                'payee_url' => $c->payee ? $resolver->urlForViewer($c->payee, $this->company, $viewer) : null,
                'bank_name' => $c->bankAccount?->displayName(),
                'amount_cents' => $c->amount_cents,
                'status' => $c->status->value,
                'href' => route('cheques.show', ['company' => $this->company->slug, 'cheque' => $c->id]),
                // Only hand-written cheques can be copied; a payroll cheque is
                // produced by its pay run, so there is nothing to re-issue here.
                'duplicate_href' => route('cheques.create', ['company' => $this->company->slug, 'from' => $c->id]),
                'pay_run_no' => null,
                'pay_run_href' => null,
            ]);

        $payroll = $this->showsPayroll
            ? PayrollCheque::query()
                ->with('bankAccount', 'payRun:id,run_no')
                ->tap(fn ($q) => SearchTerms::parse($this->search)->apply($q, DocumentSearchFields::payrollCheques()))
                ->tap($this->inFiscalYear('cheque_date'))
                ->get()
                ->map(fn ($c) => [
                    'sort_key' => $c->cheque_date->toDateString().'_'.str_pad((string) $c->id, 10, '0', STR_PAD_LEFT),
                    'type' => 'payroll',
                    'cheque_no' => $c->cheque_no,
                    'cheque_date' => $c->cheque_date->toDateString(),
                    'payee_name' => $c->payee_name,
                    // Payroll cheques link to their pay run, not the employee.
                    'payee_url' => null,
                    'bank_name' => $c->bankAccount?->displayName(),
                    'amount_cents' => $c->amount_cents,
                    'status' => $c->status->value,
                    'href' => route('pay-runs.show', ['company' => $this->company->slug, 'payRun' => $c->pay_run_id]),
                    'duplicate_href' => null,
                    'pay_run_no' => $c->payRun?->run_no,
                    'pay_run_href' => route('pay-runs.show', ['company' => $this->company->slug, 'payRun' => $c->pay_run_id]),
                ])
            : collect();

        $merged = $expense->concat($payroll)->sortByDesc('sort_key')->values();

        $perPage = 25;
        $page = $this->getPage();

        return new LengthAwarePaginator(
            $merged->forPage($page, $perPage),
            $merged->count(),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()],
        );
    }
}; ?>

<section class="w-full">
    @php($j = $company->jurisdiction)
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ $j->cheque('plural') }}</flux:heading>
            @if ($this->showsPayroll)
                <flux:subheading>{{ __('Expense and payroll :plural. For bill payments, use Bill payments.', ['plural' => mb_strtolower($j->cheque('plural'))]) }}</flux:subheading>
            @else
                <flux:subheading>{{ __('Expense :plural. For bill payments, use Bill payments.', ['plural' => mb_strtolower($j->cheque('plural'))]) }}</flux:subheading>
            @endif
        </div>

        @reaches('cheques.create')
        <flux:button variant="primary" icon="plus" :href="route('cheques.create', ['company' => $company->slug])" wire:navigate data-test="new-cheque-button">
            {{ $j->chequeLabel('write') }}
        </flux:button>
        @endreaches
    </div>

    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
        <flux:input wire:model.live.debounce.300ms="search" :placeholder="__('Search :label or payee…', ['label' => $j->chequeLabel('number')])" icon="magnifying-glass" class="sm:max-w-md" />
        <x-fiscal-year.select :years="$this->fiscalYears" />
    </div>

    {{-- Mobile: stacked cards --}}
    <div class="space-y-3 lg:hidden">
        @forelse ($this->allCheques as $cheque)
            <a href="{{ $cheque['href'] }}" wire:navigate class="block rounded-lg border border-border p-4" data-test="cheque-card">
                <div class="flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span class="font-mono font-medium">{{ $cheque['cheque_no'] }}</span>
                        @if ($cheque['type'] === 'payroll')
                            <flux:badge size="sm" color="blue">{{ __('Payroll') }}</flux:badge>
                        @endif
                    </div>
                    @switch($cheque['status'])
                        @case('draft') <flux:badge size="sm" color="amber">{{ __('Draft') }}</flux:badge> @break
                        @case('posted') <flux:badge size="sm" color="green">{{ __('Posted') }}</flux:badge> @break
                        @case('void') <flux:badge size="sm" color="zinc">{{ \App\Enums\ChequeStatus::Void->label() }}</flux:badge> @break
                    @endswitch
                </div>
                <div class="mt-1 text-sm text-muted-foreground">{{ $cheque['payee_name'] }}</div>
                <div class="mt-1 text-xs text-muted-foreground">
                    {{ $cheque['bank_name'] }}
                    @if ($cheque['pay_run_no']) · {{ $cheque['pay_run_no'] }} @endif
                </div>
                <div class="mt-3 flex items-end justify-between gap-2">
                    <div class="text-xs text-muted-foreground">{{ $cheque['cheque_date'] }}</div>
                    <div class="font-mono font-semibold">{{ number_format($cheque['amount_cents'] / 100, 2) }}</div>
                </div>
            </a>
        @empty
            <flux:text class="block py-8 text-center text-muted-foreground"><x-fiscal-year.empty :year="$this->selectedFiscalYear">{{ __('No :plural yet.', ['plural' => mb_strtolower($j->cheque('plural'))]) }}</x-fiscal-year.empty></flux:text>
        @endforelse
    </div>

    {{-- Desktop: table --}}
    <div class="hidden overflow-x-auto rounded-lg border border-border lg:block">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Date') }}</th>
                    <th class="px-4 py-2 text-left">{{ $j->chequeLabel('number') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Payee') }}</th>
                    @if ($this->showsPayroll)
                        <th class="px-4 py-2 text-left">{{ __('Pay run') }}</th>
                    @endif
                    <th class="px-4 py-2 text-left">{{ __('Bank') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                    <th class="px-4 py-2 w-10"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->allCheques as $cheque)
                    <tr data-test="cheque-row">
                        <td class="px-4 py-2 whitespace-nowrap">{{ $cheque['cheque_date'] }}</td>
                        <td class="px-4 py-2 font-mono">
                            <a href="{{ $cheque['href'] }}" wire:navigate class="underline">{{ $cheque['cheque_no'] }}</a>
                        </td>
                        <td class="px-4 py-2">
                            @if ($cheque['payee_url'])
                                <a href="{{ $cheque['payee_url'] }}" wire:navigate class="underline" data-test="cheque-payee-link">{{ $cheque['payee_name'] }}</a>
                            @else
                                {{ $cheque['payee_name'] }}
                            @endif
                        </td>
                        @if ($this->showsPayroll)
                            <td class="px-4 py-2 text-muted-foreground">
                                @if ($cheque['pay_run_href'])
                                    <a href="{{ $cheque['pay_run_href'] }}" wire:navigate class="underline">{{ $cheque['pay_run_no'] }}</a>
                                @endif
                            </td>
                        @endif
                        <td class="px-4 py-2 text-muted-foreground">{{ $cheque['bank_name'] }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($cheque['amount_cents'] / 100, 2) }}</td>
                        <td class="px-4 py-2">
                            @switch($cheque['status'])
                                @case('draft') <flux:badge color="amber">{{ __('Draft') }}</flux:badge> @break
                                @case('posted') <flux:badge color="green">{{ __('Posted') }}</flux:badge> @break
                                @case('void') <flux:badge color="zinc">{{ \App\Enums\ChequeStatus::Void->label() }}</flux:badge> @break
                            @endswitch
                        </td>
                        <td class="px-4 py-2 text-right">
                            @if ($cheque['duplicate_href'])
                                <flux:button
                                    variant="ghost"
                                    size="sm"
                                    icon="document-duplicate"
                                    :href="$cheque['duplicate_href']"
                                    wire:navigate
                                    :tooltip="__('Duplicate')"
                                    :aria-label="__('Duplicate')"
                                    data-test="duplicate-cheque-link"
                                />
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $this->showsPayroll ? 8 : 7 }}" class="px-4 py-8 text-center text-muted-foreground"><x-fiscal-year.empty :year="$this->selectedFiscalYear">{{ __('No :plural yet.', ['plural' => mb_strtolower($j->cheque('plural'))]) }}</x-fiscal-year.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $this->allCheques->links() }}</div>
</section>
