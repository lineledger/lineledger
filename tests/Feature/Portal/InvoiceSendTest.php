<?php

use App\Actions\Sales\SendInvoiceToCustomer;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Member;
use App\Models\PortalLoginLink;
use App\Models\User;
use App\Notifications\Sales\InvoiceSharedNotification;
use App\Services\Posting\InvoicePoster;
use App\Services\Reporting\InvoicePdfRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    $this->customer = Contact::create(['display_name' => 'Acme', 'email' => 'buyer@acme.test', 'is_customer' => true]);

    $this->invoice = Invoice::create([
        'contact_id' => $this->customer->id,
        'invoice_no' => 'INV-SEND-1',
        'invoice_date' => CarbonImmutable::create(2026, 5, 1),
        'due_date' => CarbonImmutable::create(2026, 5, 31),
    ]);
    $this->invoice->lines()->create([
        'account_id' => $income->id,
        'description' => 'Services',
        'quantity' => '1',
        'unit_price_cents' => 5000,
        'line_subtotal_cents' => 5000,
        'line_tax_cents' => 0,
        'line_total_cents' => 5000,
        'line_order' => 0,
    ]);
    app(InvoicePoster::class)->post($this->invoice);
    $this->invoice->refresh();
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('issues a deep-linked magic token and emails the invoice', function () {
    Notification::fake();

    InvoiceSetting::create(['company_id' => $this->company->id, 'email_from_address' => 'billing@acme.test', 'email_from_name' => 'Acme Billing']);

    app(SendInvoiceToCustomer::class)->handle($this->company, $this->invoice, ['someone@client.test'], 'Thanks for your business.', bypassOptIn: true);

    $link = PortalLoginLink::where('contact_id', $this->customer->id)->first();
    expect($link)->not->toBeNull()
        ->and($link->intended_path)->toBe('/pay/'.$this->company->slug.'/invoices/'.$this->invoice->id);

    Notification::assertSentOnDemand(
        InvoiceSharedNotification::class,
        function (InvoiceSharedNotification $notification, array $channels, AnonymousNotifiable $notifiable) {
            return $notifiable->routeNotificationFor('mail') === ['someone@client.test']
                && $notification->message === 'Thanks for your business.'
                && $notification->replyToAddress === 'billing@acme.test';
        },
    );
});

it('carries CC and BCC recipients through to the notification', function () {
    Notification::fake();

    app(SendInvoiceToCustomer::class)->handle(
        $this->company,
        $this->invoice,
        ['buyer@acme.test'],
        'Note',
        ['cc@acme.test'],
        ['bcc@acme.test'],
        bypassOptIn: true,
    );

    Notification::assertSentOnDemand(
        InvoiceSharedNotification::class,
        fn (InvoiceSharedNotification $n) => $n->cc === ['cc@acme.test'] && $n->bcc === ['bcc@acme.test'],
    );
});

it('emails from the configured address and drops the platform branding', function () {
    config(['mail.from.address' => 'books@platform.test', 'mail.no_reply_address' => null]);

    $this->mock(InvoicePdfRenderer::class, function ($mock) {
        $mock->shouldReceive('raw')->andReturn('%PDF-1.4 fake');
        $mock->shouldReceive('filename')->andReturn('invoice.pdf');
    });

    $notification = new InvoiceSharedNotification(
        invoice: $this->invoice,
        company: $this->company,
        payUrl: 'https://books.test/pay/'.$this->company->slug.'/login/tok',
        message: 'Please find your invoice attached.',
        replyToAddress: 'billing@acme.test',
        senderName: 'Acme Billing',
    );

    $mail = $notification->toMail(new AnonymousNotifiable);

    // The SMTP login owns the configured address; a made-up no-reply@ on its
    // domain was refused or dropped by providers that accepted the test email.
    expect($mail->from[0])->toBe('books@platform.test')
        ->and($mail->replyTo[0][0])->toBe('billing@acme.test')
        ->and($mail->viewData['actionUrl'])->toBe('https://books.test/pay/'.$this->company->slug.'/login/tok');

    $companyName = $this->company->brand_name ?: $this->company->name;
    $html = (string) app(Markdown::class)->render($mail->markdown, $mail->viewData);
    $body = Str::after($html, '</head>');

    expect($body)->not->toContain('LineLedger')
        ->and($html)->not->toContain('Regards')
        ->and($body)->toContain($companyName);
});

it('labels the send action for a member when the invoice belongs to one', function () {
    $member = Member::factory()->create();
    $this->invoice->update(['member_id' => $member->id]);

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice->fresh()])
        ->assertSeeHtml('Send to member')
        ->assertSeeHtml('Send invoice to member');
});

it('labels the send action for a client when the invoice has no member', function () {
    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice])
        ->assertSeeHtml('Send to client')
        ->assertSeeHtml('Send invoice to client');
});

it('sends from the invoice page modal to the confirmed address', function () {
    Notification::fake();

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice])
        ->assertSet('sendToEmail', 'buyer@acme.test')
        ->set('sendToEmail', 'changed@client.test')
        ->set('sendMessage', 'Custom note')
        ->call('sendToClient')
        ->assertHasNoErrors();

    Notification::assertSentOnDemand(
        InvoiceSharedNotification::class,
        fn ($n, $channels, AnonymousNotifiable $notifiable) => $notifiable->routeNotificationFor('mail') === ['changed@client.test'],
    );
});

it('validates the recipient email', function () {
    Notification::fake();

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice])
        ->set('sendToEmail', 'not-an-email')
        ->call('sendToClient')
        ->assertHasErrors(['sendToEmail']);

    Notification::assertNothingSent();
});

it('sends to multiple comma-separated recipients and CCs the organization when opted in', function () {
    Notification::fake();
    $this->company->update(['email' => 'office@acme.test']);
    InvoiceSetting::create(['company_id' => $this->company->id, 'email_cc_self' => true]);

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice])
        ->assertSet('sendCcSelf', true)
        ->set('sendToEmail', 'a@client.test, b@client.test')
        ->set('sendCc', 'cc@client.test')
        ->call('sendToClient')
        ->assertHasNoErrors();

    Notification::assertSentOnDemand(
        InvoiceSharedNotification::class,
        function (InvoiceSharedNotification $n, array $channels, AnonymousNotifiable $notifiable) {
            return $notifiable->routeNotificationFor('mail') === ['a@client.test', 'b@client.test']
                && $n->cc === ['cc@client.test', 'office@acme.test'];
        },
    );
});

it('copies the organization address, then the reply-to, then the sender', function (?string $email, ?string $replyTo, string $expected) {
    Notification::fake();
    $this->user->update(['email' => 'me@login.test']);
    $this->company->update(['email' => $email]);
    InvoiceSetting::create(['company_id' => $this->company->id, 'email_from_address' => $replyTo]);

    Livewire::test('pages::invoices.show', ['company' => $this->company->fresh(), 'invoice' => $this->invoice])
        ->assertSeeHtmlInOrder(['CC my business email', $expected, 'data-test="send-invoice-message"'])
        ->set('sendCcSelf', true)
        ->call('sendToClient')
        ->assertHasNoErrors();

    Notification::assertSentOnDemand(InvoiceSharedNotification::class, fn (InvoiceSharedNotification $n) => $n->cc === [$expected]);
})->with([
    'organization address' => ['office@acme.test', 'billing@acme.test', 'office@acme.test'],
    'no organization address' => [null, 'billing@acme.test', 'billing@acme.test'],
    'neither' => [null, null, 'me@login.test'],
]);

it('does not copy an address the invoice already goes to', function (string $field) {
    Notification::fake();
    $this->company->update(['email' => 'office@acme.test']);

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice])
        ->set($field, 'Office@Acme.test')
        ->set('sendCcSelf', true)
        ->call('sendToClient')
        ->assertHasNoErrors();

    Notification::assertSentOnDemand(
        InvoiceSharedNotification::class,
        fn (InvoiceSharedNotification $n) => $n->cc === ($field === 'sendCc' ? ['Office@Acme.test'] : []),
    );
})->with(['sendToEmail', 'sendCc', 'sendBcc']);

it('rejects a malformed CC address without sending', function () {
    Notification::fake();

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice])
        ->set('sendCc', 'good@client.test, bad-email')
        ->call('sendToClient')
        ->assertHasErrors(['sendCc']);

    Notification::assertNothingSent();
});

it('deep-links to the invoice after consuming the token', function () {
    $token = 'deeplinktoken';
    PortalLoginLink::create([
        'company_id' => $this->company->id,
        'contact_id' => $this->customer->id,
        'token_hash' => PortalLoginLink::hashToken($token),
        'expires_at' => CarbonImmutable::now()->addMinutes(10),
        'intended_path' => '/pay/'.$this->company->slug.'/invoices/'.$this->invoice->id,
    ]);

    $this->get(route('portal.login.consume', ['company' => $this->company->slug, 'token' => $token]))
        ->assertRedirect('/pay/'.$this->company->slug.'/invoices/'.$this->invoice->id);
});

it('shows the customer their own invoice but 404s on another', function () {
    $other = Contact::create(['display_name' => 'Other', 'email' => 'o@x.test', 'is_customer' => true]);

    $this->actingAs($this->customer, 'customer');

    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $this->invoice])
        ->assertSee('INV-SEND-1');

    $this->actingAs($other, 'customer');
    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $this->invoice])
        ->assertStatus(404);
});

it('emails from the operator\'s no-reply address when one is set', function () {
    config(['mail.from.address' => 'books@platform.test', 'mail.no_reply_address' => 'no-reply@platform.test']);
    $this->mock(InvoicePdfRenderer::class, function ($mock) {
        $mock->shouldReceive('raw')->andReturn('%PDF-1.4 fake');
        $mock->shouldReceive('filename')->andReturn('invoice.pdf');
    });

    $mail = (new InvoiceSharedNotification(
        invoice: $this->invoice,
        company: $this->company,
        payUrl: 'https://books.test/pay',
        message: 'Attached.',
        replyToAddress: 'billing@acme.test',
        senderName: 'Acme Billing',
    ))->toMail(new AnonymousNotifiable);

    expect($mail->from)->toBe(['no-reply@platform.test', 'Acme Billing'])
        ->and($mail->replyTo[0][0])->toBe('billing@acme.test');
});

it('starts the message from the customer, then the organization, then the built-in text', function () {
    $message = fn () => Livewire::test('pages::invoices.show', [
        'company' => $this->company->fresh(), 'invoice' => $this->invoice->fresh(),
    ])->get('sendMessage');

    expect($message())->toStartWith('Please find your invoice attached.');

    InvoiceSetting::create(['company_id' => $this->company->id, 'email_default_message' => 'From the organization.']);
    expect($message())->toBe('From the organization.');

    $this->customer->update(['invoice_email_message' => 'Just for Acme.']);
    expect($message())->toBe('Just for Acme.');

    $this->customer->update(['invoice_email_message' => '']);
    expect($message())->toBe('From the organization.');
});

it('writes the built-in message in the customer\'s language, not the sender\'s', function () {
    $this->customer->update(['locale' => 'fr']);

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice->fresh()])
        ->assertSet('sendMessage', fn (string $message): bool => str_starts_with($message, 'Veuillez trouver votre facture ci-jointe.'));

    expect(app()->getLocale())->toBe('en');
});

it('sends an edited message without changing the customer\'s default', function () {
    Notification::fake();
    $this->customer->update(['invoice_email_message' => 'Just for Acme.']);

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice->fresh()])
        ->set('sendMessage', 'Only this once.')
        ->call('sendToClient')
        ->assertHasNoErrors();

    Notification::assertSentOnDemand(InvoiceSharedNotification::class, fn ($n) => $n->message === 'Only this once.');
    expect($this->customer->fresh()->invoice_email_message)->toBe('Just for Acme.');
});

it('copies every address of the organization, but none the invoice already goes to', function () {
    Notification::fake();
    $this->company->update(['email' => 'office@acme.test', 'additional_emails' => ['books@acme.test', 'owner@acme.test']]);

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $this->invoice])
        ->assertSee('office@acme.test, books@acme.test, owner@acme.test')
        ->set('sendBcc', 'Books@acme.test')
        ->set('sendCcSelf', true)
        ->call('sendToClient')
        ->assertHasNoErrors();

    Notification::assertSentOnDemand(
        InvoiceSharedNotification::class,
        fn (InvoiceSharedNotification $n) => $n->cc === ['office@acme.test', 'owner@acme.test'],
    );
});
