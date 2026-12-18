<?php

use App\Actions\Sales\SendInvoiceReminder;
use App\Actions\Sales\SendInvoiceToCustomer;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\PortalLoginLink;
use App\Models\ReminderTier;
use App\Notifications\Sales\EstimateSharedNotification;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Notifications\Sales\InvoiceSharedNotification;
use App\Services\Posting\InvoicePoster;
use App\Support\Storage\StorageDisks;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;

beforeEach(function () {
    Storage::fake(StorageDisks::logos());

    $this->company = Company::factory()->create(['name' => 'Acme Books', 'brand_name' => null, 'email' => 'office@acme.test']);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->customer = Contact::create(['display_name' => 'Buyer', 'email' => 'buyer@client.test', 'is_customer' => true, 'reminder_emails_enabled' => true]);
    $this->invoice = Invoice::create([
        'contact_id' => $this->customer->id,
        'invoice_no' => 'INV-FMT-1',
        'invoice_date' => CarbonImmutable::create(2026, 5, 1),
        'due_date' => CarbonImmutable::create(2026, 5, 31),
    ]);
    $this->invoice->lines()->create([
        'account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->value('id'),
        'description' => 'Services', 'quantity' => '1', 'unit_price_cents' => 5000,
        'line_subtotal_cents' => 5000, 'line_tax_cents' => 0, 'line_total_cents' => 5000, 'line_order' => 0,
    ]);
    app(InvoicePoster::class)->post($this->invoice);
    $this->invoice->refresh();
});

afterEach(fn () => app()->forgetInstance('current_company'));

function invoiceEmailSettings(object $test, array $settings): void
{
    InvoiceSetting::updateOrCreate(['company_id' => $test->company->id], $settings);
    $test->company = $test->company->fresh();
}

/**
 * The message as the mail server gets it, through the array transport.
 */
function deliveredEmail(object $notification): Email
{
    $transport = Mail::mailer()->getSymfonyTransport();
    $transport->flush();

    Notification::route('mail', ['buyer@client.test'])->notifyNow($notification);

    return $transport->messages()->last()->getOriginalMessage();
}

function storedLogo(object $test, string $file, string $column = 'logo_path', int $width = 600, int $height = 200): void
{
    $path = Storage::disk(StorageDisks::logos())->putFileAs('logos', UploadedFile::fake()->image($file, $width, $height), $file);
    $test->company->update([$column => $path]);
}

it('emails the PDF with no link and mints no portal sign-in', function () {
    invoiceEmailSettings($this, ['email_include_link' => false]);
    Notification::fake();

    app(SendInvoiceToCustomer::class)->handle($this->company, $this->invoice, ['buyer@client.test'], 'Thanks.', bypassOptIn: true);

    expect(PortalLoginLink::count())->toBe(0);
    Notification::assertSentOnDemand(InvoiceSharedNotification::class, fn (InvoiceSharedNotification $n) => $n->payUrl === null);
});

it('renders no link in either part of a PDF-only email', function (string $class) {
    $notification = $class === InvoiceSharedNotification::class
        ? new InvoiceSharedNotification($this->invoice, $this->company, null, 'Thanks.')
        : new InvoiceReminderNotification($this->invoice, $this->company, null, 'Reminder', 'Please pay.');

    $email = deliveredEmail($notification);

    expect($email->getHtmlBody())->not->toContain('<a ')
        ->not->toContain('http://localhost')
        ->not->toContain('View &amp; pay')
        ->toContain('Acme Books')
        ->toContain('INV-FMT-1')
        ->and($email->getTextBody())->not->toContain('http')
        ->toContain('Acme Books')
        ->and($email->getAttachments())->toHaveCount(1)
        ->and($email->getAttachments()[0]->getMediaSubtype())->toBe('pdf');
})->with([InvoiceSharedNotification::class, InvoiceReminderNotification::class]);

it('keeps the link by default', function () {
    $email = deliveredEmail(new InvoiceSharedNotification($this->invoice, $this->company, 'https://pay.test/x', 'Thanks.'));

    expect($this->company->invoiceSettingsOrNew()->email_include_link)->toBeTrue()
        ->and(substr_count($email->getHtmlBody(), 'href="https://pay.test/x"'))->toBe(2)
        ->and($email->getTextBody())->toContain('https://pay.test/x');
});

it('drops the button from the built-in message and the dialog, never from a typed one', function () {
    invoiceEmailSettings($this, ['email_include_link' => false]);

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice])
        ->assertSet('sendMessage', 'Please find your invoice attached.')
        ->assertSee('They get invoice INV-FMT-1 as a PDF, with no links.')
        ->assertDontSee('They get a one-click link');

    invoiceEmailSettings($this, ['email_default_message' => 'Our own words.']);
    expect($this->company->invoiceEmailMessageFor($this->customer))->toBe('Our own words.');
});

it('sends reminders without a link and copies the organization', function () {
    invoiceEmailSettings($this, ['email_include_link' => false, 'email_cc_self' => true, 'email_from_address' => 'billing@acme.test']);
    Notification::fake();
    $tier = ReminderTier::create(['offset_days' => 1, 'subject' => 'Reminder', 'body' => 'Please pay.', 'is_active' => true]);

    expect(app(SendInvoiceReminder::class)->handle($this->company, $this->invoice, $tier))->toBeTrue()
        ->and(PortalLoginLink::count())->toBe(0);

    Notification::assertSentOnDemand(
        InvoiceReminderNotification::class,
        fn (InvoiceReminderNotification $n) => $n->payUrl === null && $n->cc === ['office@acme.test'],
    );
});

it('embeds the logo at document size, linked only when there is a link', function () {
    storedLogo($this, 'logo.png');

    $email = deliveredEmail(new InvoiceSharedNotification($this->invoice, $this->company, null, 'Thanks.'));
    $inline = collect($email->getAttachments())->first(fn ($part) => $part->getMediaType() === 'image');

    expect($inline)->not->toBeNull()
        ->and($email->getHtmlBody())->toContain('src="cid:'.$inline->getContentId().'"')
        ->toContain('width="192"')
        ->toContain('height="64"')
        ->toContain('alt="Acme Books"')
        ->not->toContain('<a ');
});

it('puts the logo on estimate emails, which keep their link', function () {
    storedLogo($this, 'logo.jpg');
    $estimate = Estimate::create(['contact_id' => $this->customer->id, 'estimate_no' => 'EST-FMT-1', 'estimate_date' => '2026-05-01']);

    $html = deliveredEmail(new EstimateSharedNotification($estimate, $this->company, 'https://estimate.test/x', 'Estimate', 'Hello.'))->getHtmlBody();

    expect($html)->toContain('src="cid:')->toContain('href="https://estimate.test/x"');
});

it('uses the document logo first and skips one an email cannot carry', function () {
    expect($this->company->emailLogo())->toBeNull();

    storedLogo($this, 'side.png', width: 40, height: 40);
    expect($this->company->emailLogo())->toMatchArray(['mime' => 'image/png', 'width' => 40, 'height' => 40]);

    storedLogo($this, 'doc.jpg', 'document_logo_path', 2000, 100);
    expect($this->company->emailLogo())->toMatchArray(['name' => 'logo.jpg', 'width' => 500, 'height' => 25]);

    Storage::disk(StorageDisks::logos())->put('logos/doc.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
    $this->company->update(['document_logo_path' => 'logos/doc.svg']);
    expect($this->company->emailLogo())->toMatchArray(['mime' => 'image/png']);

    $this->company->update(['logo_path' => 'logos/gone.png']);
    expect($this->company->emailLogo())->toBeNull();
});

it('saves the format and the default copy in settings', function () {
    Livewire::test('pages::settings.invoices', ['company' => $this->company])
        ->assertSet('emailFormat', 'link')
        ->assertSet('emailCcSelf', false)
        ->assertSee('office@acme.test')
        ->set('emailFormat', 'nonsense')
        ->call('save')
        ->assertHasErrors('emailFormat')
        ->set('emailFormat', 'pdf')
        ->set('emailCcSelf', true)
        ->call('save')
        ->assertHasNoErrors();

    $settings = $this->company->fresh()->invoiceSettingsOrNew();
    expect($settings->email_include_link)->toBeFalse()->and($settings->email_cc_self)->toBeTrue();

    Livewire::test('pages::invoices.show', ['company' => $this->company->fresh(), 'invoice' => $this->invoice])
        ->assertSet('sendCcSelf', true);
});
