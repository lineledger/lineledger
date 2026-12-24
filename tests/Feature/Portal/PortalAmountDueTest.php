<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Portal\RecordStripePayment;
use App\Actions\Sales\SaveCreditMemo;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Sales\CustomerAmountDue;
use App\Services\Stripe\StripePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Stripe\PaymentIntent;

/*
 * What the portal asks a customer for: their open invoices less the credit on
 * their account, never across currencies.
 */

beforeEach(function () {
    Notification::fake();
    CarbonImmutable::setTestNow('2026-10-29 15:00:00');

    $this->company = Company::factory()->create(['currency_code' => 'CAD', 'timezone' => 'UTC']);
    $this->company->forceFill(['stripe_account_id' => 'acct_test'])->save();
    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'email' => 'ap@acme.test', 'is_customer' => true]);

    $this->creditMemo = function (Contact $customer, int $cents): CreditMemo {
        $memo = app(SaveCreditMemo::class)->handle([
            'contact_id' => $customer->id,
            'credit_memo_date' => '2026-10-20',
            'lines' => [['account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail()->id, 'quantity' => '1', 'unit_price_cents' => $cents]],
        ]);
        app(CreditMemoPoster::class)->post($memo);

        return $memo->fresh();
    };

    $this->foreignCustomer = function (): Contact {
        app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
        $this->company->refresh();

        return Contact::create(['display_name' => 'US Buyer', 'email' => 'ap@us.test', 'is_customer' => true, 'currency_code' => 'USD']);
    };

    // What the portal hands to Stripe, without Stripe.
    $this->fakeStripe = function (): void {
        $this->charged = null;
        $this->mock(StripePaymentService::class, fn ($mock) => $mock->shouldReceive('createPaymentIntent')->andReturnUsing(
            function (Company $company, int $cents, array $metadata): PaymentIntent {
                $this->charged = ['cents' => $cents, ...$metadata];

                return PaymentIntent::constructFrom(['id' => 'pi_test', 'client_secret' => 'secret_test']);
            },
        ));
    };

    // Stripe's report that the payment went through, as the webhook records it:
    // nobody is signed in.
    $this->settle = function (): CustomerReceipt {
        auth()->shouldUse('web');

        return app(RecordStripePayment::class)->handle(
            $this->company, 'pi_test', $this->charged['cents'], 0, (int) $this->charged['contact_id'],
            array_map('intval', explode(',', $this->charged['invoice_ids'])),
        );
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

it('takes the customer\'s credit off Total due and off what Pay now charges', function () {
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-10-01');
    ($this->creditMemo)($this->customer, 4000);
    ($this->fakeStripe)();
    $this->actingAs($this->customer, 'customer');

    $dashboard = Livewire::test('pages::portal.dashboard', ['company' => $this->company])
        ->assertSeeInOrder(['Total due', '60.00', 'CAD', '40.00 CAD of credit on your account'])
        ->assertSeeHtml('portal-pay-now');
    expect($dashboard->instance()->totalDue)->toBe(6000);

    Livewire::test('pages::portal.pay', ['company' => $this->company])
        ->assertSee('Paying 60.00 CAD')
        ->call('preparePayment')
        ->assertSet('clientSecret', 'secret_test');
    expect($this->charged)->toBe(['cents' => 6000, 'contact_id' => (string) $this->customer->id, 'invoice_ids' => (string) $invoice->id]);

    $receipt = ($this->settle)();

    // All of it pays the invoice, and the customer now owes nothing.
    $invoice->refresh();
    expect((int) $receipt->amount_cents)->toBe(6000)
        ->and($receipt->unappliedCents())->toBe(0)
        ->and((int) $invoice->amount_paid_cents)->toBe(6000)
        ->and($invoice->status)->toBe(InvoiceStatus::Partial)
        ->and($this->customer->fresh()->recomputeArBalance())->toBe(0);

    $this->actingAs($this->customer, 'customer');
    $after = Livewire::test('pages::portal.dashboard', ['company' => $this->company])->assertDontSeeHtml('portal-pay-now');
    expect($after->instance()->totalDue)->toBe(0);
});

it('counts a payment that was never applied to an invoice as credit', function () {
    overpaymentInvoice($this->customer, 10000, '2026-10-01');
    overpaymentReceipt($this->customer, 2500, date: '2026-10-05');
    $this->actingAs($this->customer, 'customer');

    expect(Livewire::test('pages::portal.dashboard', ['company' => $this->company])->instance()->totalDue)->toBe(7500);
});

it('spreads a payment made with credit over the oldest invoices first', function () {
    $older = overpaymentInvoice($this->customer, 10000, '2026-09-01');
    $newer = overpaymentInvoice($this->customer, 5000, '2026-10-01');
    ($this->creditMemo)($this->customer, 4000);
    ($this->fakeStripe)();
    $this->actingAs($this->customer, 'customer');

    Livewire::test('pages::portal.pay', ['company' => $this->company])->call('preparePayment');
    expect($this->charged['cents'])->toBe(11000);
    ($this->settle)();

    expect($older->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and((int) $newer->fresh()->amount_paid_cents)->toBe(1000)
        ->and($this->customer->fresh()->recomputeArBalance())->toBe(0);
});

it('asks for nothing, and offers no payment, when credit covers everything', function () {
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-10-01');
    ($this->creditMemo)($this->customer, 15000);
    $this->mock(StripePaymentService::class, fn ($mock) => $mock->shouldNotReceive('createPaymentIntent'));
    $this->actingAs($this->customer, 'customer');

    $dashboard = Livewire::test('pages::portal.dashboard', ['company' => $this->company])->assertDontSeeHtml('portal-pay-now');
    expect($dashboard->instance()->totalDue)->toBe(0);
    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $invoice])->assertDontSeeHtml('portal-invoice-pay');
    Livewire::test('pages::portal.pay', ['company' => $this->company])->assertRedirect(route('portal.dashboard', ['company' => $this->company->slug]));
});

it('still charges the full balance of a customer without credit, from the invoice too', function () {
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-10-01');
    ($this->fakeStripe)();
    $this->actingAs($this->customer, 'customer');

    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $invoice])->assertSeeHtml('portal-invoice-pay');
    Livewire::test('pages::portal.dashboard', ['company' => $this->company])->assertDontSee('of credit on your account');
    Livewire::test('pages::portal.pay', ['company' => $this->company])->call('preparePayment');
    ($this->settle)();

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('does not use another customer\'s credit, or another organization\'s', function () {
    overpaymentInvoice($this->customer, 10000, '2026-10-01');
    $other = Contact::create(['display_name' => 'Other', 'is_customer' => true]);
    ($this->creditMemo)($other, 4000);

    expect(app(CustomerAmountDue::class)->totals($this->company, $this->customer))
        ->toBe(['CAD' => ['open' => 10000, 'credit' => 0, 'due' => 10000]]);

    $elsewhere = Company::factory()->create();
    expect(app(CustomerAmountDue::class)->totals($elsewhere, $this->customer))->toBe([]);
});

it('totals a foreign balance in its own currency, net of credit in that currency, and does not charge it', function () {
    $buyer = ($this->foreignCustomer)();
    $invoice = paymentRateForeignInvoice($buyer, 100000, '1.35', '2026-10-01');
    ExchangeRate::create(['company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD', 'rate' => '1.40', 'rate_date' => '2026-10-20', 'source' => ExchangeRate::SOURCE_API]);
    ($this->creditMemo)($buyer, 25000);
    $this->mock(StripePaymentService::class, fn ($mock) => $mock->shouldNotReceive('createPaymentIntent'));
    $this->actingAs($buyer, 'customer');

    $dashboard = Livewire::test('pages::portal.dashboard', ['company' => $this->company])
        ->assertSeeInOrder(['Total due', '750.00', 'USD', '250.00 USD of credit on your account'])
        ->assertSee('A balance in USD can’t be paid by card here')
        ->assertDontSeeHtml('portal-pay-now');
    expect($dashboard->html())->not->toContain('CAD');

    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $invoice])
        ->assertSee('1,000.00 USD')
        ->assertDontSee('CAD')
        ->assertDontSeeHtml('portal-invoice-pay');
    Livewire::test('pages::portal.pay', ['company' => $this->company])->assertRedirect();
});

it('keeps currencies apart for a customer billed in two', function () {
    $buyer = ($this->foreignCustomer)();
    paymentRateForeignInvoice($buyer, 100000, '1.35', '2026-10-01');
    $home = overpaymentInvoice($buyer, 20000, '2026-10-02');
    ($this->fakeStripe)();
    $this->actingAs($buyer, 'customer');

    $dashboard = Livewire::test('pages::portal.dashboard', ['company' => $this->company])
        ->assertSeeInOrder(['200.00', 'CAD', '1,000.00', 'USD'])
        ->assertSeeHtml('portal-pay-now');
    expect($dashboard->instance()->totalDue)->toBe(20000);

    Livewire::test('pages::portal.pay', ['company' => $this->company])->call('preparePayment');
    expect($this->charged)->toMatchArray(['cents' => 20000, 'invoice_ids' => (string) $home->id]);

    $receipt = ($this->settle)();
    expect($receipt->currency_code)->toBeNull()
        ->and($home->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('says which currency a statement is in', function () {
    $buyer = ($this->foreignCustomer)();
    paymentRateForeignInvoice($buyer, 100000, '1.35', '2026-10-01');
    $this->actingAs($buyer, 'customer');

    // Statements are kept in the home currency, at each invoice's rate.
    Livewire::test('pages::portal.statement', ['company' => $this->company])->assertSee('1,350.00 CAD');
});
