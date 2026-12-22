<?php

use App\Enums\DeletableDocumentType;
use App\Enums\InboxItemStatus;
use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Models\Asset;
use App\Models\Attachment;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DeadlineOccurrence;
use App\Models\DocumentFolder;
use App\Models\InboxItem;
use App\Services\AttachmentService;
use App\Support\Access\RouteGate;
use App\Support\Contacts\ContactLinkResolver;
use App\Support\Text\RecordLabel;
use Flux\Flux;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Attachment index')] class extends Component {
    use WithPagination;

    public Company $company;

    #[Url(as: 'q')]
    public string $search = '';

    public ?int $editingId = null;

    public string $editDescription = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openDescriptionEditor(int $id): void
    {
        $attachment = Attachment::findOrFail($id);

        $this->editingId = $attachment->id;
        $this->editDescription = (string) $attachment->description;

        Flux::modal('attachment-description-modal')->show();
    }

    #[Requires(null, PermissionAction::Modify)]
    public function saveDescription(AttachmentService $service): void
    {
        $this->validate(['editDescription' => ['nullable', 'string', 'max:500']]);

        $service->setDescription(Attachment::findOrFail($this->editingId), $this->editDescription);

        $this->editingId = null;

        Flux::modal('attachment-description-modal')->close();

        Flux::toast(variant: 'success', text: __('Description updated.'));
    }

    #[Computed]
    public function attachments()
    {
        return Attachment::query()
            ->where('attachable_type', '!=', (new DocumentFolder)->getMorphClass())
            ->with(['attachable' => fn (MorphTo $attachable) => $attachable->morphWith([
                BankReconciliation::class => ['account'],
                BankStatementImport::class => ['account'],
                DeadlineOccurrence::class => ['deadline'],
            ]), 'uploadedBy'])
            ->when($this->search !== '', fn ($q) => $q->where('original_filename', 'like', '%'.$this->search.'%'))
            ->latest()
            ->paginate(25);
    }

    /**
     * Resolve an attachment's source record to a human label, a type name, and
     * (where a web detail page exists) a deep link.
     *
     * @return array{type: string, label: string, url: ?string}
     */
    public function source(Attachment $attachment): array
    {
        $model = $attachment->attachable;
        $document = DeletableDocumentType::forClass($attachment->attachable_type);

        if ($document !== null) {
            return [
                'type' => RecordLabel::type($attachment->attachable_type, $this->company),
                'label' => RecordLabel::number($model) ?? '—',
                'url' => $model === null ? null : $this->link($document->showRoute(), [
                    $document->routeParameter() => $model->getKey(),
                    ...$document->indexRouteParametersFor($model),
                ]),
            ];
        }

        return match ($attachment->attachable_type) {
            Asset::class => ['type' => __('Fixed asset'), 'label' => $model->name ?? '—', 'url' => $model === null ? null : $this->link('assets.show', ['asset' => $model->id])],
            Contact::class => ['type' => __('Contact'), 'label' => $model->display_name ?? '—', 'url' => $model === null ? null : app(ContactLinkResolver::class)->urlForViewer($model, $this->company, auth()->user())],
            DeadlineOccurrence::class => ['type' => __('Deadline'), 'label' => $model->deadline->title ?? '—', 'url' => $model === null ? null : $this->link('deadlines.index', ['view' => 'list', 'occurrence' => $model->id])],
            BankReconciliation::class => ['type' => __('Bank reconciliation'), 'label' => $model?->accountAndStatementDate() ?? '—', 'url' => $this->reconciliationLink($model)],
            // No page of its own: an import is worked on from Import statement, whichever came last.
            BankStatementImport::class => ['type' => __('Bank statement import'), 'label' => $this->importLabel($model), 'url' => null],
            InboxItem::class => $this->inboxSource($model),
            default => ['type' => __('Other'), 'label' => '—', 'url' => null],
        };
    }

    /**
     * A link to one of this organization's pages, or null when the viewer
     * couldn't open it.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function link(string $routeName, array $parameters): ?string
    {
        return RouteGate::reaches($routeName, $this->company, auth()->user())
            ? route($routeName, ['company' => $this->company->slug, ...$parameters])
            : null;
    }

    /** One still in progress is worked on from the reconcile page; only a finished one has its own. */
    private function reconciliationLink(?BankReconciliation $rec): ?string
    {
        return match (true) {
            $rec === null => null,
            $rec->isInProgress() => $this->link('banking.reconcile', ['account' => $rec->account_id]),
            default => $this->link('banking.reconciliations.show', ['reconciliation' => $rec->id]),
        };
    }

    /** The account and the statement's last day, or the day it was uploaded when the file gave none. */
    private function importLabel(?BankStatementImport $import): string
    {
        return $import === null ? '—' : implode(', ', array_filter([
            $import->account ? "{$import->account->code} — {$import->account->displayName()}" : null,
            ($import->statement_end_date ?? $import->created_at)?->toDateString(),
        ]));
    }

    /**
     * An inbox file links back to its item: one awaiting review to its review
     * page, a dismissed one to the Inbox's Dismissed list (where it can be
     * restored or deleted with its file), any other to the Inbox.
     *
     * @return array{type: string, label: string, url: ?string}
     */
    private function inboxSource(?InboxItem $item): array
    {
        if ($item === null) {
            return ['type' => __('Inbox'), 'label' => '—', 'url' => null];
        }

        $label = $item->original_filename ?? '—';

        if ($item->status === InboxItemStatus::Dismissed) {
            return [
                'type' => __('Inbox'),
                'label' => __(':name (dismissed)', ['name' => $label]),
                'url' => $this->link('inbox.index', ['view' => 'dismissed']),
            ];
        }

        $url = $item->status === InboxItemStatus::NeedsReview
            ? $this->link('inbox.show', ['item' => $item->id])
            : $this->link('inbox.index', []);

        return ['type' => __('Inbox'), 'label' => $label, 'url' => $url];
    }
}; ?>

<section class="w-full">
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Attachment index') }}</flux:heading>
            <flux:subheading>{{ __('Every file attached to a transaction across this organization.') }}</flux:subheading>
        </div>

        <flux:button icon="folder" :href="route('documents.index', ['company' => $company->slug])" wire:navigate>
            {{ __('Repository') }}
        </flux:button>
    </div>

    <div class="mb-4">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ __('Search file name…') }}" icon="magnifying-glass" class="sm:max-w-md" data-test="attachment-search" />
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('File') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Attached to') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Uploaded by') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Date') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Size') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->attachments as $attachment)
                    @php ($src = $this->source($attachment))
                    <tr data-test="attachment-row">
                        <td class="px-4 py-2">
                            <x-attachment-link :attachment="$attachment" :company="$company" />
                        </td>
                        <td class="px-4 py-2">
                            <button type="button" wire:click="openDescriptionEditor({{ $attachment->id }})"
                                class="group flex items-center gap-1.5 text-left hover:underline" data-test="attachment-description">
                                @if ($attachment->description)
                                    <span class="text-muted-foreground">{{ $attachment->description }}</span>
                                @else
                                    <span class="text-muted-foreground">{{ __('Add description') }}</span>
                                @endif
                                <flux:icon.pencil-square class="size-3 shrink-0 text-muted-foreground opacity-0 transition group-hover:opacity-100" />
                            </button>
                        </td>
                        <td class="px-4 py-2">
                            <span class="text-muted-foreground">{{ $src['type'] }}</span>
                            @if ($src['url'])
                                <a href="{{ $src['url'] }}" wire:navigate class="ml-1 font-mono underline">{{ $src['label'] }}</a>
                            @else
                                <span class="ml-1 font-mono">{{ $src['label'] }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $attachment->uploadedBy?->name ?? '—' }}</td>
                        <td class="px-4 py-2 text-right whitespace-nowrap">{{ $attachment->created_at?->toDateString() }}</td>
                        <td class="px-4 py-2 text-right font-mono whitespace-nowrap">{{ $attachment->humanSize() }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ __('No attachments found.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $this->attachments->links() }}</div>

    {{-- Description modal --}}
    <flux:modal name="attachment-description-modal" class="max-w-md">
        <form wire:submit="saveDescription" class="space-y-6">
            <flux:heading size="lg">{{ __('Edit description') }}</flux:heading>
            <flux:textarea wire:model="editDescription" :label="__('Description')" rows="3"
                :placeholder="__('Optional note about this file…')" data-test="attachment-description-input" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="attachment-description-submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
