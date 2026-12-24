<?php

use App\Actions\Payroll\EmailPayStatements;
use App\Actions\Payroll\SavePayRun;
use App\Enums\Activity;
use App\Enums\PayBasis;
use App\Enums\PermissionAction;
use App\Enums\SensitiveFeature;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\PayrollSchedule;
use App\Models\PayRun;
use App\Notifications\Payroll\PayStatementNotification;
use App\Services\Payroll\CalculatePayRun;
use App\Services\Posting\PayRunPoster;
use App\Support\Access\Grant;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true, 'slug' => 'maple']);
    app()->instance('current_company', $this->company);
    $this->user = actAsCompanyOwner($this->company);
    $this->schedule = PayrollSchedule::factory()->create();

    $this->ana = epsEmployee('Ana', 'ana@example.com');
    $this->ben = epsEmployee('Ben', 'ben@example.com');
    $this->cal = epsEmployee('Cal', null);
    $this->run = epsRun([$this->ana, $this->ben, $this->cal]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function epsEmployee(string $name, ?string $email): Contact
{
    $contact = Contact::create(['display_name' => $name, 'is_employee' => true, 'email' => $email]);
    EmployeePayrollProfile::factory()->create([
        'contact_id' => $contact->id,
        'province_of_employment' => 'AB',
        'pay_basis' => PayBasis::Hourly->value,
        'hourly_rate_cents' => 2500,
        'payroll_schedule_id' => test()->schedule->id,
    ]);

    return $contact;
}

/** @param  list<Contact>  $contacts */
function epsRun(array $contacts, bool $post = true): PayRun
{
    $run = app(SavePayRun::class)->handle([
        'payroll_schedule_id' => test()->schedule->id,
        'period_start_date' => '2025-06-01',
        'period_end_date' => '2025-06-14',
        'pay_date' => '2025-06-20',
        'bank_account_id' => Account::query()->where('code', '1000')->firstOrFail()->id,
        'lines' => array_map(fn (Contact $c): array => ['contact_id' => $c->id, 'hours_worked' => 80], $contacts),
    ]);
    app(CalculatePayRun::class)->calculate($run);

    if ($post) {
        app(PayRunPoster::class)->post($run->fresh());
    }

    return $run->fresh();
}

function epsPage(PayRun $run)
{
    return Livewire::test('pages::payroll.pay-runs.show', ['company' => test()->company, 'payRun' => $run]);
}

it('emails each employee their own statement and records it on the row', function () {
    Notification::fake();
    $lines = $this->run->lines->keyBy('contact_id');

    epsPage($this->run)
        ->call('openEmailStatements')
        ->assertSet('emailLineIds', [(string) $lines[$this->ana->id]->id, (string) $lines[$this->ben->id]->id])
        ->assertSee('No email address on file')
        ->call('emailStatements')
        ->assertHasNoErrors()
        ->assertSee('to ana@example.com');

    foreach ([$this->ana, $this->ben] as $employee) {
        Notification::assertSentToTimes($employee, PayStatementNotification::class, 1);
        Notification::assertSentTo($employee, fn (PayStatementNotification $n): bool => $n->line->contact_id === $employee->id && $n->attachPdf && $n->includeLink);
    }
    Notification::assertNotSentTo($this->cal, PayStatementNotification::class);

    expect($lines[$this->ana->id]->fresh())
        ->statement_emailed_to->toBe('ana@example.com')
        ->statement_emailed_at->not->toBeNull();

    // Opened again, nobody is ticked: everyone who can be has been emailed.
    epsPage($this->run)->call('openEmailStatements')->assertSet('emailLineIds', [])
        ->call('emailStatements')->assertHasErrors('emailLineIds')
        ->tap(fn ($page) => expect(substr_count($page->html(), 'Choose at least one employee.'))->toBe(1))
        ->call('openEmailStatements', $lines[$this->ben->id]->id)
        ->assertSet('emailLineIds', [(string) $lines[$this->ben->id]->id]);
});

it('builds the email in the employee\'s language, with the PDF and no pay figures', function () {
    $this->company->update(['payroll_contact_email' => 'payroll@maple.test']);
    $this->ana->update(['locale' => 'fr']);
    $line = $this->run->lines->firstWhere('contact_id', $this->ana->id);

    $notification = new PayStatementNotification($line, $this->company->fresh(), attachPdf: true, includeLink: true);

    // As on the queue: no organization bound, the employee's language applied.
    app()->forgetInstance('current_company');
    app()->setLocale($this->ana->fresh()->preferredLocale());
    $mail = $notification->toMail($this->ana);
    $html = (string) $mail->render();

    expect($mail->subject)->toStartWith('Votre relevé de paie de')
        ->and($mail->replyTo[0][0])->toBe('payroll@maple.test')
        ->and($mail->cc)->toBe([])->and($mail->bcc)->toBe([])
        ->and($mail->rawAttachments)->toHaveCount(1)
        ->and($mail->rawAttachments[0]['data'])->toStartWith('%PDF')
        ->and($html)->toContain('/my-pay/maple')
        ->and($html)->not->toContain('2,000.00')->not->toContain('2 000,00');
});

it('sends what Payroll settings choose', function (bool $pdf, bool $link) {
    Notification::fake();

    Livewire::test('pages::settings.payroll', ['company' => $this->company])
        ->set('f_email_pdf', $pdf)->set('f_email_link', $link)
        ->call('save')->assertHasNoErrors();

    $line = $this->run->lines->firstWhere('contact_id', $this->ana->id);
    app(EmailPayStatements::class)->handle($this->company->fresh(), $this->run, [$line->id]);

    Notification::assertSentTo($this->ana, function (PayStatementNotification $n) use ($pdf, $link): bool {
        $mail = $n->toMail($this->ana);

        return count($mail->rawAttachments) === (int) $pdf
            && str_contains((string) $mail->render(), '/my-pay/maple') === $link;
    });
})->with([[true, false], [false, true], [true, true]]);

it('refuses settings that would send an empty email', function () {
    Livewire::test('pages::settings.payroll', ['company' => $this->company])
        ->set('f_email_pdf', false)->set('f_email_link', false)
        ->call('save')->assertHasErrors('f_email_pdf');
});

it('leaves the link out for someone who has left, and refuses them when only the link is sent', function () {
    Notification::fake();
    $this->ana->payrollProfile->update(['is_active' => false]);
    $line = $this->run->lines->firstWhere('contact_id', $this->ana->id);

    app(EmailPayStatements::class)->handle($this->company, $this->run, [$line->id]);
    Notification::assertSentTo($this->ana, fn (PayStatementNotification $n): bool => $n->attachPdf && ! $n->includeLink);

    $this->company->update(['settings' => ['pay_statement' => ['email_pdf' => false, 'email_link' => true]]]);
    expect(fn () => app(EmailPayStatements::class)->handle($this->company->fresh(), $this->run, [$line->id]))
        ->toThrow(ValidationException::class);
});

it('refuses a run that is not posted, and one voided before the email goes out', function () {
    Notification::fake();
    $draft = epsRun([epsEmployee('Dee', 'dee@example.com')], post: false);

    expect(fn () => app(EmailPayStatements::class)->handle($this->company, $draft, $draft->lines->pluck('id')->all()))
        ->toThrow(ValidationException::class);
    epsPage($draft)->call('openEmailStatements')->assertForbidden();
    Notification::assertNothingSent();

    $notification = new PayStatementNotification($this->run->lines->first(), $this->company, true, true);
    expect($notification->shouldSend($this->ana, 'mail'))->toBeTrue();

    app(PayRunPoster::class)->void($this->run->fresh());
    expect($notification->shouldSend($this->ana, 'mail'))->toBeFalse();
});

it('never emails a line of another run or another organization', function () {
    Notification::fake();
    $eve = epsEmployee('Eve', 'eve@example.com');
    $otherRun = epsRun([$eve]);

    epsPage($this->run)
        ->set('emailLineIds', [(string) $otherRun->lines->first()->id])
        ->call('emailStatements')
        ->assertHasErrors('emailLineIds');

    $foreign = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]);
    app()->instance('current_company', $foreign);
    $this->schedule = PayrollSchedule::factory()->create();
    $foreignRun = epsRun([epsEmployee('Fay', 'fay@example.com')]);
    app()->instance('current_company', $this->company);

    epsPage($this->run)
        ->set('emailLineIds', [(string) $foreignRun->lines()->withoutGlobalScopes()->first()->id])
        ->call('emailStatements')
        ->assertHasErrors('emailLineIds');

    Notification::assertNothingSent();
});

it('needs the Print permission on pay runs', function () {
    Notification::fake();
    $viewer = grantedMember($this->company, [Activity::PayRuns->value => Grant::partial(PermissionAction::View)]);
    $id = $this->run->lines->first()->id;

    Livewire::actingAs($viewer)->test('pages::payroll.pay-runs.show', ['company' => $this->company, 'payRun' => $this->run])
        ->assertOk()
        ->assertDontSee('data-test="email-statements-button"', false)
        ->set('emailLineIds', [(string) $id])
        ->call('emailStatements')
        ->assertForbidden();

    Notification::assertNothingSent();
});

it('is held while customer email needs two-factor authentication', function () {
    Notification::fake();
    config(['security.two_factor_required_for' => [SensitiveFeature::CustomerEmail->value]]);

    expect(fn () => app(EmailPayStatements::class)->handle($this->company, $this->run, [$this->run->lines->first()->id]))
        ->toThrow(TwoFactorRequiredException::class);

    Notification::assertNothingSent();
    expect($this->run->lines()->whereNotNull('statement_emailed_at')->exists())->toBeFalse();
});
