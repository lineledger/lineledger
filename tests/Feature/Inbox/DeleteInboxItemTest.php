<?php

use App\Actions\Documents\DeleteInboxItem;
use App\Enums\AccountSubtype;
use App\Enums\InboxItemSource;
use App\Enums\InboxItemStatus;
use App\Enums\PredefinedRole;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BankStatementImport;
use App\Models\Company;
use App\Models\InboxItem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');

    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);

    // An inbox item with its file on the fake disk, linked the way the Inbox
    // upload and the email ingest link it (polymorphic + attachment_id).
    $this->stage = function (InboxItemStatus $status, ?Company $company = null): InboxItem {
        $company ??= $this->company;

        $item = InboxItem::withoutGlobalScopes()->forceCreate([
            'company_id' => $company->id,
            'source' => InboxItemSource::Upload,
            'status' => $status,
            'original_filename' => 'receipt.pdf',
            'mime' => 'application/pdf',
        ]);

        $path = 'attachments/'.$company->id.'/inbox_items/'.$item->id.'/'.Str::ulid().'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 fake receipt');

        $attachment = Attachment::withoutGlobalScopes()->forceCreate([
            'company_id' => $company->id,
            'attachable_type' => $item->getMorphClass(),
            'attachable_id' => $item->id,
            'disk' => 'local',
            'path' => $path,
            'original_filename' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 21,
        ]);

        $item->forceFill(['attachment_id' => $attachment->id])->save();

        return $item->refresh();
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('deletes a dismissed item with its attachment row and file', function () {
    $item = ($this->stage)(InboxItemStatus::Dismissed);
    $attachment = Attachment::findOrFail($item->attachment_id);

    Livewire::test('pages::inbox.index', ['company' => $this->company])
        ->set('view', 'dismissed')
        ->assertSee('receipt.pdf')
        ->call('deleteItem', $item->id)
        ->assertHasNoErrors();

    expect(InboxItem::withTrashed()->find($item->id))->toBeNull()
        ->and(Attachment::find($attachment->id))->toBeNull();
    Storage::disk('local')->assertMissing($attachment->path);
});

it('deletes a failed or unreviewed item straight from the active list', function (InboxItemStatus $status) {
    $item = ($this->stage)($status);
    $path = Attachment::findOrFail($item->attachment_id)->path;

    Livewire::test('pages::inbox.index', ['company' => $this->company])
        ->assertSeeHtml('data-test="inbox-delete"')
        ->call('deleteItem', $item->id);

    expect(InboxItem::withTrashed()->find($item->id))->toBeNull();
    Storage::disk('local')->assertMissing($path);
})->with([
    'failed' => InboxItemStatus::Failed,
    'needs review' => InboxItemStatus::NeedsReview,
]);

it('refuses a promoted item and leaves the document its file', function () {
    $item = ($this->stage)(InboxItemStatus::Promoted);
    $item->forceFill(['promoted_document_type' => 'bill', 'promoted_document_id' => 999])->save();
    $attachment = Attachment::findOrFail($item->attachment_id);

    expect(fn () => app(DeleteInboxItem::class)->handle($item))->toThrow(ValidationException::class);

    expect(InboxItem::find($item->id))->not->toBeNull()
        ->and(Attachment::find($attachment->id))->not->toBeNull();
    Storage::disk('local')->assertExists($attachment->path);

    Livewire::test('pages::inbox.index', ['company' => $this->company])
        ->assertDontSeeHtml('data-test="inbox-delete"');
});

it('refuses an item the OCR job is still reading', function () {
    $item = ($this->stage)(InboxItemStatus::Processing);

    expect(fn () => app(DeleteInboxItem::class)->handle($item))->toThrow(ValidationException::class);

    Livewire::test('pages::inbox.index', ['company' => $this->company])
        ->call('deleteItem', $item->id);

    expect(InboxItem::find($item->id))->not->toBeNull();
});

it('keeps a file a bank statement import also points at', function () {
    $item = ($this->stage)(InboxItemStatus::Dismissed);
    $attachment = Attachment::findOrFail($item->attachment_id);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    BankStatementImport::factory()->create(['account_id' => $bank->id, 'attachment_id' => $attachment->id]);

    app(DeleteInboxItem::class)->handle($item);

    expect(InboxItem::withTrashed()->find($item->id))->toBeNull()
        ->and(Attachment::find($attachment->id))->not->toBeNull();
    Storage::disk('local')->assertExists($attachment->path);
});

it('lists dismissed items only on the dismissed view and restores them', function () {
    $dismissed = ($this->stage)(InboxItemStatus::Dismissed);
    $dismissed->forceFill(['original_filename' => 'dismissed.pdf'])->save();
    $active = ($this->stage)(InboxItemStatus::NeedsReview);
    $active->forceFill(['original_filename' => 'active.pdf'])->save();

    $page = Livewire::test('pages::inbox.index', ['company' => $this->company])
        ->assertSee('active.pdf')
        ->assertDontSee('dismissed.pdf')
        ->set('view', 'dismissed')
        ->assertSee('dismissed.pdf')
        ->assertDontSee('active.pdf')
        ->call('restore', $dismissed->id);

    expect($dismissed->refresh()->status)->toBe(InboxItemStatus::NeedsReview);

    $page->assertSee('No dismissed documents.');
});

it('restores a dismissed promoted item as promoted', function () {
    $item = ($this->stage)(InboxItemStatus::Dismissed);
    $item->forceFill(['promoted_document_type' => 'bill', 'promoted_document_id' => 999])->save();

    Livewire::test('pages::inbox.index', ['company' => $this->company])
        ->call('restore', $item->id);

    expect($item->refresh()->status)->toBe(InboxItemStatus::Promoted);
});

it('needs Delete on the Inbox to delete an item', function () {
    $item = ($this->stage)(InboxItemStatus::Dismissed);

    Livewire::actingAs(predefinedRoleMember($this->company, PredefinedRole::Sales))
        ->test('pages::inbox.index', ['company' => $this->company])
        ->call('deleteItem', $item->id)
        ->assertForbidden();

    expect(InboxItem::find($item->id))->not->toBeNull();
});

it('cannot delete another organization\'s inbox item', function () {
    // The create guard stamps the bound company, so stage it while bound to its own.
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $foreign = ($this->stage)(InboxItemStatus::Dismissed, $other);
    app()->instance('current_company', $this->company);

    expect($foreign->company_id)->toBe($other->id);

    Livewire::test('pages::inbox.index', ['company' => $this->company])
        ->call('deleteItem', $foreign->id)
        ->assertNotFound();

    expect(InboxItem::withoutGlobalScopes()->find($foreign->id))->not->toBeNull();
});

it('labels inbox files in the attachment index and links dismissed ones to the dismissed view', function () {
    ($this->stage)(InboxItemStatus::Dismissed);

    Livewire::test('pages::documents.attached-index', ['company' => $this->company])
        ->assertSee('receipt.pdf (dismissed)')
        ->assertSeeHtml(e(route('inbox.index', ['company' => $this->company->slug, 'view' => 'dismissed'])))
        ->assertDontSee('InboxItem');
});
