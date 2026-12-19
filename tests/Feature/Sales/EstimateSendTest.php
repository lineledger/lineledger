<?php

use App\Actions\Access\AssignMemberRoles;
use App\Actions\Access\SaveRole;
use App\Actions\Sales\SendEstimateToCustomer;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\EstimateResponse;
use App\Enums\EstimateStatus;
use App\Enums\PermissionAction;
use App\Enums\SensitiveFeature;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Models\Company;
use App\Models\EstimateEmail;
use App\Models\InvoiceSetting;
use App\Models\User;
use App\Notifications\Sales\EstimateSharedNotification;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Reporting\EstimatePdfRenderer;
use App\Support\Access\Grant;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['timezone' => 'UTC']);
    $this->owner = actAsCompanyOwner($this->company);
    $this->estimate = emailableEstimate($this->company);
    $this->page = fn () => Livewire::test('pages::estimates.show', ['company' => $this->company->fresh(), 'estimate' => $this->estimate->fresh()]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('emails the estimate from the dialog and records the send', function () {
    Notification::fake();
    $this->company->update(['email' => 'office@us.test']);
    InvoiceSetting::create(['company_id' => $this->company->id, 'email_cc_self' => true, 'email_from_address' => 'sales@us.test']);

    ($this->page)()
        ->assertSet('sendToEmail', 'buyer@acme.test')
        ->assertSet('sendSubject', 'Estimate EST-SEND-1 from '.$this->company->brandDisplayName())
        ->assertSee('office@us.test')
        ->assertSeeHtml('data-test="send-estimate-button"')
        ->assertDontSeeHtml('data-test="send-estimate-open"')
        ->assertDontSeeHtml('data-test="estimate-emails"')
        ->set('sendToEmail', 'a@client.test, b@client.test')
        ->set('sendCc', 'cc@client.test')
        ->set('sendBcc', 'bcc@client.test')
        ->set('sendSubject', 'Your shed')
        ->set('sendMessage', 'As discussed.')
        ->call('sendToClient')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="estimate-emails"')
        ->assertSee('a@client.test, b@client.test');

    Notification::assertSentOnDemand(
        EstimateSharedNotification::class,
        fn (EstimateSharedNotification $n, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routeNotificationFor('mail') === ['a@client.test', 'b@client.test']
            && $n->cc === ['cc@client.test', 'office@us.test']
            && $n->bcc === ['bcc@client.test']
            && $n->subject === 'Your shed'
            && $n->message === 'As discussed.'
            && $n->replyToAddress === 'sales@us.test',
    );

    $email = EstimateEmail::query()->sole();

    expect($email->estimate_id)->toBe($this->estimate->id)
        ->and($email->user_id)->toBe($this->owner->id)
        ->and($email->sent_to)->toBe('a@client.test, b@client.test')
        ->and($email->cc)->toBe('cc@client.test, office@us.test')
        ->and($email->bcc)->toBe('bcc@client.test')
        ->and($email->subject)->toBe('Your shed')
        ->and($this->estimate->fresh()->status)->toBe(EstimateStatus::Pending);
});

it('keeps every send and marks the estimate in the list', function () {
    Notification::fake();
    $list = fn () => Livewire::test('pages::estimates.index', ['company' => $this->company]);

    $list()->assertDontSeeHtml('data-test="estimate-emailed"');

    ($this->page)()->call('sendToClient')->set('sendToEmail', 'second@acme.test')->call('sendToClient')->assertHasNoErrors();

    $list()->assertSeeHtml('data-test="estimate-emailed"');
    ($this->page)()->assertSeeInOrder(['second@acme.test', 'buyer@acme.test']);
});

it('refuses bad recipients and a blank subject without sending', function (string $field, string $value) {
    Notification::fake();

    ($this->page)()->set($field, $value)->call('sendToClient')->assertHasErrors([$field]);

    Notification::assertNothingSent();
    expect(EstimateEmail::query()->count())->toBe(0);
})->with([
    'malformed To' => ['sendToEmail', 'not-an-email'],
    'no To' => ['sendToEmail', ' , '],
    'malformed CC' => ['sendCc', 'good@client.test, bad'],
    'blank subject' => ['sendSubject', ''],
    'long subject' => ['sendSubject', str_repeat('a', 151)],
]);

it('limits how many people one email goes to', function () {
    Notification::fake();
    $many = array_map(fn (int $i): string => "p{$i}@acme.test", range(1, 11));

    expect(fn () => app(SendEstimateToCustomer::class)->handle($this->company, $this->estimate, $many, 'S', 'M'))
        ->toThrow(ValidationException::class);
    Notification::assertNothingSent();
});

it('attaches the PDF and links to the estimate on APP_URL', function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'books@platform.test', 'mail.no_reply_address' => null]);
    $this->mock(EstimatePdfRenderer::class, function ($mock) {
        $mock->shouldReceive('raw')->once()->andReturn('%PDF-1.4 fake');
        $mock->shouldReceive('filename')->andReturn('estimate-EST-SEND-1.pdf');
    });

    request()->headers->set('HOST', 'attacker.example');
    app(SendEstimateToCustomer::class)->handle($this->company, $this->estimate, ['buyer@acme.test'], 'Your shed', 'Hello there.');

    $mail = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    $html = (string) $mail->getHtmlBody();

    expect($mail->getSubject())->toBe('Your shed')
        ->and($mail->getFrom()[0]->getAddress())->toBe('books@platform.test')
        ->and($mail->getAttachments()[0]->getFilename())->toBe('estimate-EST-SEND-1.pdf')
        ->and($html)->toContain('Hello there.')
        ->and($html)->toContain('100.00')
        ->and($html)->not->toContain('attacker.example')
        ->and(preg_match('~http://localhost/pay/'.$this->company->slug.'/estimates/([A-Za-z0-9]{48})"~', $html, $link))->toBe(1)
        ->and(EstimateEmail::query()->sole()->token_hash)->toBe(hash('sha256', $link[1]));
});

it('writes the email in the customer\'s language and opens the page in it', function () {
    config(['mail.default' => 'array']);
    $this->estimate->contact->update(['locale' => 'fr']);

    ($this->page)()
        ->assertSet('sendSubject', fn (string $s): bool => str_starts_with($s, 'Soumission EST-SEND-1 de '))
        ->assertSet('sendMessage', fn (string $m): bool => str_starts_with($m, 'Veuillez trouver votre soumission ci-jointe.'))
        ->call('sendToClient')
        ->assertHasNoErrors();

    $mail = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    expect((string) $mail->getHtmlBody())->toContain(e(__('View estimate', [], 'fr')))->not->toContain('?lang=')
        ->and(app()->getLocale())->toBe('en');
});

it('starts the message from the customer, then the organization, then the built-in text', function () {
    $message = fn () => ($this->page)()->get('sendMessage');

    expect($message())->toStartWith('Please find your estimate attached.');

    // The invoice messages talk about paying, so they are never used here.
    InvoiceSetting::create(['company_id' => $this->company->id, 'email_default_message' => 'Pay us.']);
    $this->estimate->contact->update(['invoice_email_message' => 'Pay us, Acme.']);
    expect($message())->toStartWith('Please find your estimate attached.');

    Livewire::test('pages::settings.invoices', ['company' => $this->company->fresh()])
        ->set('estimateEmailDefaultMessage', ' From the organization. ')
        ->call('save')
        ->assertHasNoErrors();
    expect($message())->toBe('From the organization.');

    $this->estimate->contact->update(['estimate_email_message' => 'Just for Acme.']);
    expect($message())->toBe('Just for Acme.');
});

it('opens the send dialog after Save & send, without sending', function () {
    Notification::fake();

    Livewire::test('pages::estimates.form', ['company' => $this->company, 'estimate' => $this->estimate])
        ->set('memo', 'Changed')
        ->call('saveAndSend')
        ->assertHasNoErrors()
        ->assertRedirect(route('estimates.show', ['company' => $this->company->slug, 'estimate' => $this->estimate->id]));

    expect($this->estimate->fresh()->memo)->toBe('Changed');
    Notification::assertNothingSent();

    $url = route('estimates.show', ['company' => $this->company->slug, 'estimate' => $this->estimate->id]);
    $this->owner->forceFill(['email_verified_at' => now()])->save();

    $this->withSession(['send_estimate' => $this->estimate->id])->get($url)->assertOk()->assertSee('data-test="send-estimate-open"', false);
    $this->withSession(['send_estimate' => $this->estimate->id + 1])->get($url)->assertOk()->assertDontSee('data-test="send-estimate-open"', false);
});

it('lets only members who may print estimates send one', function () {
    Notification::fake();
    $role = app(SaveRole::class)->handle($this->company, $this->owner, null, 'Estimator', null, [
        Activity::Estimates->value => Grant::partial(PermissionAction::View, PermissionAction::Create, PermissionAction::Modify),
    ]);
    $user = User::factory()->create();
    $this->company->memberships()->create(['user_id' => $user->id, 'role' => CompanyRole::Custom, 'sections' => []]);
    app(AssignMemberRoles::class)->handle($this->company, $this->owner, $user, [$role->id]);
    $this->actingAs($user);

    ($this->page)()
        ->assertDontSeeHtml('data-test="send-estimate-button"')
        ->call('sendToClient')
        ->assertForbidden();

    Livewire::test('pages::estimates.form', ['company' => $this->company, 'estimate' => $this->estimate])
        ->assertDontSeeHtml('data-test="save-and-send-estimate-button"')
        ->call('saveAndSend')
        ->assertForbidden();

    Notification::assertNothingSent();
});

it('keeps to the two-factor rule for customer email', function () {
    Notification::fake();
    config(['security.two_factor_required_for' => [SensitiveFeature::CustomerEmail->value]]);

    expect(fn () => app(SendEstimateToCustomer::class)->handle($this->company, $this->estimate, ['buyer@acme.test'], 'S', 'M'))
        ->toThrow(TwoFactorRequiredException::class);

    Notification::assertNothingSent();
    expect(EstimateEmail::query()->count())->toBe(0);
});

it('warns when the customer will not be able to answer', function () {
    ($this->page)()->assertDontSeeHtml('data-test="send-estimate-unanswerable"');

    $this->estimate->update(['status' => EstimateStatus::Accepted]);
    ($this->page)()->assertSee('no longer pending');

    $this->estimate->update(['status' => EstimateStatus::Pending, 'expires_on' => now()->subDay()->toDateString()]);
    ($this->page)()->assertSee('the link will not open it');
});

it('removes the record of its emails with the estimate', function () {
    Notification::fake();
    app(SendEstimateToCustomer::class)->handle($this->company, $this->estimate, ['buyer@acme.test'], 'S', 'M')
        ->update(['response' => EstimateResponse::Accepted]);

    app(TransactionDeleter::class)->delete($this->estimate->fresh(), $this->owner);

    expect(EstimateEmail::query()->count())->toBe(0);
});
