<?php

use App\Actions\Sales\SaveCreditMemo;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\InvoiceReminderLog;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Services\Posting\CreditMemoPoster;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Credit on a customer's account (credit memos, payments not applied to an
 * invoice) counts against what a reminder asks for, oldest invoice first.
 */

beforeEach(function () {
    Notification::fake();
    CarbonImmutable::setTestNow('2026-10-29 15:00:00');

    $this->company = Company::factory()->create(['currency_code' => 'CAD', 'timezone' => 'UTC']);
    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'email' => 'ap@acme.test', 'is_customer' => true, 'reminder_emails_enabled' => true]);

    $this->credit = function (int $cents): CreditMemo {
        $memo = app(SaveCreditMemo::class)->handle([
            'contact_id' => $this->customer->id,
            'credit_memo_date' => '2026-10-20',
            'lines' => [['account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail()->id, 'quantity' => '1', 'unit_price_cents' => $cents]],
        ]);
        app(CreditMemoPoster::class)->post($memo);

        return $memo->fresh();
    };

    $this->run = fn () => $this->artisan('reminders:send', ['company' => $this->company->id, '--sync' => true])->assertSuccessful();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

it('does not remind a customer whose credit covers what they owe', function () {
    overpaymentInvoice($this->customer, 10000, '2026-10-15');
    ($this->credit)(6000);
    overpaymentReceipt($this->customer, 4000, date: '2026-10-21');

    ($this->run)();

    Notification::assertNothingSent();
    expect(InvoiceReminderLog::query()->count())->toBe(0);

    // Not on the list to chase by hand either.
    $this->actingAs(actAsCompanyOwner($this->company));
    Livewire::test('pages::reminders.index', ['company' => $this->company])->assertSee('No invoices need a reminder right now.');
});

it('asks only for what is left after the credit', function () {
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-10-15');
    ($this->credit)(4000);

    $this->actingAs(actAsCompanyOwner($this->company));
    Livewire::test('pages::reminders.index', ['company' => $this->company])->assertSee('60.00')->assertDontSee('100.00');

    ($this->run)();

    Notification::assertSentOnDemand(InvoiceReminderNotification::class, function (InvoiceReminderNotification $reminder) use ($invoice): bool {
        $detail = $reminder->toMail(new AnonymousNotifiable)->viewData['detailLine'];

        expect($reminder->body)->toContain('60.00 CAD')->not->toContain('100.00')
            ->and($detail)->toContain($invoice->invoice_no.' — 60.00 CAD outstanding after the credit on your account');

        return true;
    });
});

it('takes the credit off the oldest invoice first, so the reminders never add up to more than is owed', function () {
    $oldest = overpaymentInvoice($this->customer, 10000, '2026-09-01');
    $middle = overpaymentInvoice($this->customer, 5000, '2026-10-01');
    $newest = overpaymentInvoice($this->customer, 3000, '2026-10-15');
    ($this->credit)(12000);

    ($this->run)();

    expect(InvoiceReminderLog::query()->orderBy('invoice_id')->pluck('invoice_id')->all())->toBe([$middle->id, $newest->id]);
    $asked = collect();
    Notification::assertSentOnDemand(InvoiceReminderNotification::class, function (InvoiceReminderNotification $reminder) use ($asked): bool {
        $asked[$reminder->invoice->id] = $reminder->amountDueCents;

        return true;
    });
    expect($asked->all())->toBe([$middle->id => 3000, $newest->id => 3000])
        ->and($asked->sum())->toBe($this->customer->fresh()->recomputeArBalance())
        ->and($asked->has($oldest->id))->toBeFalse();
});

it('reminds again once the credit is gone', function () {
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-10-15');
    $memo = ($this->credit)(10000);
    ($this->run)();
    Notification::assertNothingSent();

    app(CreditMemoPoster::class)->void($memo);
    ($this->run)();

    Notification::assertSentOnDemandTimes(InvoiceReminderNotification::class, 1);
    expect(InvoiceReminderLog::query()->sole()->invoice_id)->toBe($invoice->id);
});

it('is not put off by another customer\'s credit', function () {
    overpaymentInvoice($this->customer, 10000, '2026-10-15');
    overpaymentReceipt(Contact::create(['display_name' => 'Other', 'is_customer' => true]), 10000, date: '2026-10-21');

    ($this->run)();

    Notification::assertSentOnDemandTimes(InvoiceReminderNotification::class, 1);
});
