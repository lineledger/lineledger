<?php

use App\Actions\Sales\SaveEstimate;
use App\Enums\EstimateResponse;
use App\Enums\EstimateStatus;
use App\Enums\PredefinedRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\User;
use App\Notifications\Sales\EstimateAnsweredNotification;
use App\Services\Deletion\TransactionDeleter;
use App\Services\EditLocks\EditLockManager;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * The link in an estimate email: nobody signs in, and the token opens that one
 * estimate until it expires.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-06-15 12:00:00');

    $this->company = Company::factory()->create(['timezone' => 'UTC']);
    $this->estimate = emailableEstimate($this->company);
    $this->token = str_repeat('a', 48);
    $this->email = estimateLink($this->estimate, $this->token);

    $this->url = fn (?string $token = null, ?Company $company = null): string => route('portal.estimates.show', [
        'company' => ($company ?? $this->company)->slug, 'token' => $token ?? $this->token,
    ]);
    $this->page = fn () => Livewire::test('pages::portal.estimate', ['company' => $this->company->fresh(), 'token' => $this->token]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

function estimateLink(Estimate $estimate, string $token): EstimateEmail
{
    return EstimateEmail::create([
        'company_id' => $estimate->company_id,
        'estimate_id' => $estimate->id,
        'sent_to' => 'buyer@acme.test',
        'subject' => 'Estimate',
        'token_hash' => EstimateEmail::hashToken($token),
    ]);
}

/** Save the estimate again through the app's own write path, with changes. */
function resaveEstimate(Estimate $estimate, array $changes = [], int $unitPriceCents = 10000): void
{
    app(SaveEstimate::class)->handle([
        'contact_id' => $estimate->contact_id,
        'estimate_date' => $estimate->estimate_date->toDateString(),
        'expires_on' => $estimate->expires_on?->toDateString(),
        'lines' => [[
            'account_id' => $estimate->lines()->value('account_id'),
            'description' => 'Garden shed',
            'quantity' => '1',
            'unit_price_cents' => $unitPriceCents,
        ]],
        ...$changes,
    ], $estimate);
}

it('opens without signing in, and opening it changes nothing', function () {
    app()->forgetInstance('current_company');

    $this->get(($this->url)())
        ->assertOk()
        ->assertSee('EST-SEND-1')
        ->assertSee('Garden shed')
        ->assertSee('data-test="portal-estimate-accept"', false);
    $this->get(route('portal.estimates.pdf', ['company' => $this->company->slug, 'token' => $this->token]))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $this->assertGuest('customer');
    expect($this->estimate->fresh()->status)->toBe(EstimateStatus::Pending);
});

it('opens when no customer has an address on file', function () {
    Contact::query()->update(['email' => null]);
    app()->forgetInstance('current_company');

    $this->get(($this->url)())->assertOk()->assertSee('EST-SEND-1');
});

it('takes the customer\'s answer once and shows it to staff', function (string $method, EstimateResponse $response, string $marker) {
    ($this->page)()
        ->set('name', ' Dana Buyer ')
        ->set('note', 'Start in July.')
        ->call($method)
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="'.$marker.'"')
        ->assertDontSeeHtml('data-test="portal-estimate-respond"');

    expect($this->estimate->fresh()->status)->toBe($response->status());

    $email = $this->email->fresh();
    expect($email->response)->toBe($response)
        ->and($email->responder_name)->toBe('Dana Buyer')
        ->and($email->response_note)->toBe('Start in July.')
        ->and($email->response_total_cents)->toBe(10000)
        ->and($email->responded_at->toDateTimeString())->toBe('2026-06-15 12:00:00');

    actAsCompanyOwner($this->company);
    Livewire::test('pages::estimates.show', ['company' => $this->company, 'estimate' => $this->estimate->fresh()])
        ->assertSeeHtml('data-test="estimate-email-response"')
        ->assertSee('Dana Buyer')
        ->assertSee('Start in July.');
})->with([
    'accept' => ['accept', EstimateResponse::Accepted, 'portal-estimate-accepted'],
    'reject' => ['reject', EstimateResponse::Rejected, 'portal-estimate-rejected'],
]);

it('needs a name', function () {
    ($this->page)()->set('name', '  ')->call('accept')->assertHasErrors(['name' => 'required']);

    expect($this->estimate->fresh()->status)->toBe(EstimateStatus::Pending);
});

it('counts only the first of two answers', function () {
    $first = ($this->page)()->set('name', 'First');
    $second = ($this->page)()->set('name', 'Second');

    $first->call('accept')->assertHasNoErrors();
    $second->call('reject')->assertHasErrors(['response']);

    expect($this->estimate->fresh()->status)->toBe(EstimateStatus::Accepted)
        ->and($this->email->fresh()->responder_name)->toBe('First');
});

it('refuses an answer to a price the customer did not see', function (bool $locks) {
    config(['edit_locks.enabled' => $locks]);
    $page = ($this->page)()->set('name', 'Dana');

    resaveEstimate($this->estimate, unitPriceCents: 99900);

    $page->call('accept')->assertHasErrors(['response']);
    expect($this->estimate->fresh()->status)->toBe(EstimateStatus::Pending);

    ($this->page)()->assertSee('999.00')->set('name', 'Dana')->call('accept')->assertHasNoErrors();
    expect($this->email->fresh()->response_total_cents)->toBe(99900);
})->with(['with edit locks' => true, 'with edit locks off' => false]);

it('refuses an answer while staff have it open, and after they changed it', function () {
    $staff = actAsCompanyOwner($this->company);
    $locks = app(EditLockManager::class);
    $page = ($this->page)()->set('name', 'Dana');

    $lock = $locks->acquire($this->estimate, $staff);
    $page->call('accept')->assertHasErrors(['response'])->assertSee('is updating this estimate right now');

    // Same total, different wording: only the edit lock can tell.
    resaveEstimate($this->estimate, ['customer_message' => 'Without delivery.']);
    $locks->afterHolderCall($this->estimate, $lock->token);
    $locks->release($lock->token, $staff);

    $page->call('accept')->assertHasErrors(['response'])->assertSee('Reload it to see the latest version');
    expect($this->estimate->fresh()->status)->toBe(EstimateStatus::Pending);

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
    ($this->page)()->set('name', 'Dana')->call('accept')->assertHasNoErrors();
});

it('shows a settled estimate without asking for an answer', function (EstimateStatus $status, string $marker) {
    $this->estimate->update(['status' => $status]);

    ($this->page)()
        ->assertSeeHtml('data-test="'.$marker.'"')
        ->assertDontSeeHtml('data-test="portal-estimate-respond"')
        ->set('name', 'Dana')
        ->call('accept')
        ->assertHasErrors(['response']);

    expect($this->estimate->fresh()->status)->toBe($status);
})->with([
    'accepted' => [EstimateStatus::Accepted, 'portal-estimate-accepted'],
    'converted' => [EstimateStatus::Converted, 'portal-estimate-accepted'],
    'rejected' => [EstimateStatus::Rejected, 'portal-estimate-rejected'],
]);

it('works through the expiry date, then shows nothing of the estimate', function () {
    CarbonImmutable::setTestNow('2026-07-15 23:00:00');
    $this->get(($this->url)())->assertOk()->assertSee('EST-SEND-1');
    $open = ($this->page)()->set('name', 'Dana');

    CarbonImmutable::setTestNow('2026-07-16 00:30:00');
    $open->call('accept')->assertHasErrors(['response']);
    $this->get(($this->url)())
        ->assertOk()
        ->assertSee('data-test="portal-estimate-expired"', false)
        ->assertDontSee('EST-SEND-1')
        ->assertDontSee('Garden shed');
    $this->get(route('portal.estimates.pdf', ['company' => $this->company->slug, 'token' => $this->token]))
        ->assertRedirect(($this->url)());

    // Extending the estimate extends the link already sent.
    $this->estimate->update(['expires_on' => '2026-07-31']);
    $this->get(($this->url)())->assertSee('EST-SEND-1');
});

it('works for 90 days when the estimate has no expiry date', function () {
    $this->estimate->update(['expires_on' => null]);

    $this->travelTo(now()->addDays(89));
    $this->get(($this->url)())->assertSee('EST-SEND-1');

    $this->travel(2)->days();
    $this->get(($this->url)())->assertSee('data-test="portal-estimate-expired"', false);
});

it('answers 404 to an unknown token, another organization\'s, and a deleted estimate', function () {
    $other = Company::factory()->create();

    $this->get(($this->url)(str_repeat('b', 48)))->assertNotFound();
    $this->get(($this->url)(null, $other))->assertNotFound();

    app()->instance('current_company', $this->company);
    app(TransactionDeleter::class)->delete($this->estimate, actAsCompanyOwner($this->company));
    $this->get(($this->url)())->assertNotFound();
});

it('stops opening for the previous customer once the estimate is someone else\'s', function () {
    resaveEstimate($this->estimate);
    $this->get(($this->url)())->assertOk();

    $new = Contact::create(['display_name' => 'New Co', 'is_customer' => true]);
    resaveEstimate($this->estimate, ['contact_id' => $new->id]);

    $this->get(($this->url)())->assertNotFound();
    expect($this->email->fresh()->token_hash)->toBeNull();
});

it('takes no answer in a read-only organization', function () {
    makeCompanyReadOnly($this->company);

    ($this->page)()
        ->assertSee('EST-SEND-1')
        ->assertDontSeeHtml('data-test="portal-estimate-respond"')
        ->set('name', 'Dana')
        ->call('accept')
        ->assertHasErrors(['response']);

    expect($this->estimate->fresh()->status)->toBe(EstimateStatus::Pending);
});

it('opens in the customer\'s language without changing the visitor\'s own', function () {
    $this->estimate->contact->update(['locale' => 'fr']);
    app()->forgetInstance('current_company');

    $this->get(($this->url)())
        ->assertOk()
        ->assertSee('Accepter la soumission')
        ->assertCookieMissing(Locales::COOKIE);

    $this->withCookie(Locales::COOKIE, 'en')->get(($this->url)())->assertSee('Accept estimate');
});

it('emails whoever sent the estimate as soon as the customer answers', function (string $method, string $subject, string $line) {
    Notification::fake();
    $owner = actAsCompanyOwner($this->company);
    $sender = predefinedRoleMember($this->company, PredefinedRole::Sales);
    $this->email->update(['user_id' => $sender->id]);

    ($this->page)()->set('name', 'Dana Buyer')->set('note', 'Start in July. [Pay here](https://evil.test)')->call($method)->assertHasNoErrors();

    Notification::assertSentToTimes($sender, EstimateAnsweredNotification::class, 1);
    Notification::assertNotSentTo($owner, EstimateAnsweredNotification::class);
    Notification::assertSentTo($sender, EstimateAnsweredNotification::class, function ($notification) use ($sender, $subject, $line) {
        $mail = $notification->toMail($sender);
        $html = (string) $mail->render();

        expect($mail->subject)->toBe($subject.$this->company->name)
            ->and($mail->introLines[0])->toBe($line)
            ->and($mail->actionUrl)->toEndWith("/{$this->company->slug}/estimates/{$this->estimate->id}")
            ->and($html)->toContain('Start in July.')
            ->and($html)->not->toContain('href="https://evil.test"');

        return true;
    });
})->with([
    'accept' => ['accept', 'Estimate EST-SEND-1 accepted by Acme — ', 'Dana Buyer accepted estimate EST-SEND-1 for Acme, 100.00 CAD.'],
    'reject' => ['reject', 'Estimate EST-SEND-1 rejected by Acme — ', 'Dana Buyer rejected estimate EST-SEND-1 for Acme, 100.00 CAD.'],
]);

it('emails the owner when the sender can no longer see the estimate', function (Closure $sender) {
    Notification::fake();
    $owner = actAsCompanyOwner($this->company);
    $user = $sender($this->company);
    $this->email->update(['user_id' => $user?->id]);

    ($this->page)()->set('name', 'Dana')->call('accept')->assertHasNoErrors();

    Notification::assertSentToTimes($owner, EstimateAnsweredNotification::class, 1);
    Notification::assertCount(1);
})->with([
    'no sender on record' => [fn () => null],
    'left the organization' => [fn () => User::factory()->create()],
    'account disabled' => [fn (Company $company) => tap(predefinedRoleMember($company, PredefinedRole::Sales), fn (User $user) => $user->forceFill(['disabled_at' => now()])->save())],
    'role without estimates' => [fn (Company $company) => predefinedRoleMember($company, PredefinedRole::PayrollProcessor)],
]);

it('emails nobody when the answer is refused', function () {
    Notification::fake();
    actAsCompanyOwner($this->company);
    $this->estimate->update(['status' => EstimateStatus::Rejected]);

    ($this->page)()->set('name', 'Dana')->call('accept')->assertHasErrors(['response']);

    Notification::assertNothingSent();
});

it('keeps the answer when the email to staff cannot be sent', function () {
    actAsCompanyOwner($this->company);
    $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('Queue is down'));
    Notification::clearResolvedInstances();
    Notification::swap(app(Dispatcher::class));

    ($this->page)()->set('name', 'Dana')->call('accept')->assertHasNoErrors();

    expect($this->estimate->fresh()->status)->toBe(EstimateStatus::Accepted);
});

it('keeps an estimate open all through its last day, wherever the organization is', function (string $timezone, string $lastMoment, string $nextDay) {
    $company = Company::factory()->create(['timezone' => $timezone]);
    $estimate = emailableEstimate($company, data: ['estimate_date' => '2026-07-01', 'expires_on' => '2026-07-15']);

    $this->travelTo($lastMoment);
    expect($estimate->isPastExpiryDate())->toBeFalse();

    $this->travelTo($nextDay);
    expect($estimate->isPastExpiryDate())->toBeTrue();
})->with([
    'Vancouver' => ['America/Vancouver', '2026-07-16 06:59:00', '2026-07-16 07:01:00'],
    'London in summer' => ['Europe/London', '2026-07-15 22:59:00', '2026-07-15 23:01:00'],
    'Tokyo' => ['Asia/Tokyo', '2026-07-15 14:59:00', '2026-07-15 15:01:00'],
]);
