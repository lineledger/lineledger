<?php

// The per-organization attachment quota (ATTACHMENT_QUOTA_MB): off by default.
// When set, an upload that won't fit is refused with the organization's usage,
// wherever files come in.

use App\Enums\AccountSubtype;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BankStatementImport;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\InboxItem;
use App\Models\User;
use App\Services\AttachmentService;
use App\Support\Storage\AttachmentQuota;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bill = Bill::create([
        'contact_id' => Contact::factory()->vendor()->create()->id,
        'bill_type' => BillType::Vendor,
        'bill_no' => 'BILL-1',
        'bill_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(),
        'status' => BillStatus::Draft,
    ]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/** An attachment of $kilobytes already on the bill, as if uploaded earlier. */
function quotaStoredAttachment(Bill $bill, int $kilobytes): Attachment
{
    return Attachment::create([
        'attachable_type' => $bill->getMorphClass(),
        'attachable_id' => $bill->id,
        'disk' => 'local',
        'path' => 'attachments/earlier/'.uniqid().'.pdf',
        'original_filename' => 'earlier.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => $kilobytes * 1024,
    ]);
}

it('sets no limit unless one is configured', function () {
    expect(config('filesystems.attachment_quota_mb'))->toBe(0)
        ->and(app(AttachmentQuota::class)->limitBytes($this->company))->toBeNull();

    Livewire::test('pages::bills.show', ['company' => $this->company, 'bill' => $this->bill])
        ->set('newAttachments', [UploadedFile::fake()->create('big.pdf', 9000, 'application/pdf')])
        ->call('uploadAttachments')
        ->assertHasNoErrors();

    $this->get(route('documents.index', $this->company))
        ->assertOk()
        ->assertDontSee('data-test="attachment-storage-usage"', false);
});

it('refuses an upload that won’t fit, saying how much is used', function () {
    config(['filesystems.attachment_quota_mb' => 1]);
    quotaStoredAttachment($this->bill, 900);

    Livewire::test('pages::bills.show', ['company' => $this->company, 'bill' => $this->bill])
        ->set('newAttachments', [UploadedFile::fake()->create('scan.pdf', 200, 'application/pdf')])
        ->call('uploadAttachments')
        ->assertHasErrors(['newAttachments.0'])
        ->assertSee('Not enough file storage left for this organization (900 KB of 1 MB used).');

    expect(Attachment::query()->count())->toBe(1);

    // 900 KB + 100 KB still fits in 1 MB (1,024 KB).
    Livewire::test('pages::bills.show', ['company' => $this->company, 'bill' => $this->bill])
        ->set('newAttachments', [UploadedFile::fake()->create('small.pdf', 100, 'application/pdf')])
        ->call('uploadAttachments')
        ->assertHasNoErrors();

    expect(Attachment::query()->count())->toBe(2);
});

it('measures a multi-file upload as a whole', function () {
    config(['filesystems.attachment_quota_mb' => 1]);

    Livewire::test('pages::bills.show', ['company' => $this->company, 'bill' => $this->bill])
        ->set('newAttachments', [
            UploadedFile::fake()->create('a.pdf', 600, 'application/pdf'),
            UploadedFile::fake()->create('b.pdf', 600, 'application/pdf'),
        ])
        ->call('uploadAttachments')
        ->assertHasErrors(['newAttachments.0']);

    expect(Attachment::query()->count())->toBe(0);
});

it('frees space as soon as a file is deleted', function () {
    config(['filesystems.attachment_quota_mb' => 1]);
    $earlier = quotaStoredAttachment($this->bill, 1024);
    $quota = app(AttachmentQuota::class);

    expect($quota->allows($this->company, 1))->toBeFalse();

    $earlier->delete();

    expect($quota->allows($this->company, 1024 * 1024))->toBeTrue();
});

it('counts only the organization’s own files', function () {
    config(['filesystems.attachment_quota_mb' => 1]);
    $other = Company::factory()->create();

    app()->instance('current_company', $other);
    quotaStoredAttachment($this->bill, 5 * 1024);
    app()->instance('current_company', $this->company);
    quotaStoredAttachment($this->bill, 100);

    $quota = app(AttachmentQuota::class);

    expect($quota->usedBytes($this->company))->toBe(100 * 1024)
        ->and($quota->usedBytes($other))->toBe(5 * 1024 * 1024)
        ->and($quota->allows($this->company, 900 * 1024))->toBeTrue();
});

it('refuses a bank statement the organization has no room for', function () {
    config(['filesystems.attachment_quota_mb' => 1]);
    quotaStoredAttachment($this->bill, 1020);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $csv = "Date,Description,Amount,Balance\n".str_repeat("2026-01-05,COFFEE SHOP,-4.50,995.50\n", 400);

    Livewire::test('pages::banking.import', ['company' => $this->company])
        ->set('account_id', $bank->id)
        ->set('upload', UploadedFile::fake()->createWithContent('statement.csv', $csv))
        ->call('startImport')
        ->assertHasErrors(['upload']);

    expect(BankStatementImport::query()->count())->toBe(0);
});

it('stops an upload that skipped validation when it is stored', function () {
    config(['filesystems.attachment_quota_mb' => 1]);
    quotaStoredAttachment($this->bill, 1000);
    Storage::disk('local')->put('livewire-tmp/late.pdf', str_repeat('x', 100 * 1024));

    expect(fn () => app(AttachmentService::class)->upload($this->bill, [new TemporaryUploadedFile('late.pdf', 'local')], $this->user->id))
        ->toThrow(ValidationException::class, 'Not enough file storage left for this organization');

    expect(Attachment::query()->count())->toBe(1);
});

it('drops an emailed attachment the organization has no room for', function () {
    Queue::fake();
    config([
        'filesystems.attachment_quota_mb' => 1,
        'inbox.email.enabled' => true,
        'inbox.email.signing_secret' => 'whsec_test_secret',
        'inbox.email.domain' => 'inbox.example.com',
    ]);
    $this->company->forceFill(['inbound_email_token' => 'tok_quota', 'inbound_email_enabled' => true])->save();
    quotaStoredAttachment($this->bill, 1024);

    $body = (string) json_encode([
        'From' => $this->user->email,
        'Subject' => 'Receipt',
        'Attachments' => [['Name' => 'receipt.pdf', 'ContentType' => 'application/pdf', 'Content' => base64_encode('%PDF-1.4 fake receipt')]],
    ]);

    $this->call('POST', '/inbound-email/tok_quota', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_INBOUND_SIGNATURE' => hash_hmac('sha256', $body, 'whsec_test_secret'),
    ], $body)->assertOk()->assertJson(['staged' => 0]);

    expect(InboxItem::query()->count())->toBe(0);
});

it('shows the organization’s usage on the Documents page when there is a limit', function () {
    config(['filesystems.attachment_quota_mb' => 2048]);
    Attachment::create([
        'attachable_type' => $this->bill->getMorphClass(),
        'attachable_id' => $this->bill->id,
        'disk' => 'local',
        'path' => 'attachments/earlier/archive.pdf',
        'original_filename' => 'archive.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => (int) (1.2 * 1024 ** 3),
    ]);

    $this->get(route('documents.index', $this->company))
        ->assertOk()
        ->assertSee('File storage: 1.2 GB of 2 GB used');
});
