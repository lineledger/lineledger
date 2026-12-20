<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\EstimateResponse;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\EstimateEmail;
use App\Models\ReminderTier;
use App\Notifications\Portal\PortalPaymentReceiptNotification;
use App\Notifications\Sales\EstimateAnsweredNotification;
use App\Notifications\Sales\EstimateSharedNotification;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Notifications\Sales\InvoiceSharedNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Livewire\Livewire;

/*
 * Amounts in a customer's email carry the currency of the document they come from.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD', 'timezone' => 'UTC']);
    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();
    $this->buyer = Contact::create(['display_name' => 'US Buyer', 'email' => 'ap@us.test', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->local = Contact::create(['display_name' => 'Local', 'email' => 'ap@local.test', 'is_customer' => true]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('labels an invoice and its reminder with the invoice\'s own currency', function () {
    $foreign = paymentRateForeignInvoice($this->buyer, 100000, '1.35');
    $home = overpaymentInvoice($this->local, 100000);
    $tier = ReminderTier::ensureDefaultsFor($this->company)->firstWhere('offset_days', 1);

    foreach ([[$foreign, '1,000.00 USD'], [$home, '1,000.00 CAD']] as [$invoice, $amount]) {
        $shared = (new InvoiceSharedNotification($invoice, $this->company, null, 'Hello'))->toMail(new AnonymousNotifiable);
        $reminder = (new InvoiceReminderNotification($invoice, $this->company, null, 'Subject', 'Body'))->toMail(new AnonymousNotifiable);

        expect($shared->viewData['detailLine'])->toContain($amount)
            ->and($reminder->viewData['detailLine'])->toContain($amount)
            ->and($tier->renderBody($invoice))->toContain($amount);
    }
});

it('labels an estimate with the customer\'s currency, in the email, on its page and in the answer', function () {
    $estimate = emailableEstimate($this->company, ['currency_code' => 'USD']);
    $email = EstimateEmail::create([
        'company_id' => $this->company->id, 'estimate_id' => $estimate->id, 'subject' => 'Estimate', 'token_hash' => EstimateEmail::hashToken('link'),
        'sent_to' => 'ap@us.test', 'response' => EstimateResponse::Accepted, 'responder_name' => 'Pat', 'response_total_cents' => $estimate->total_cents, 'responded_at' => now(),
    ]);
    $amount = number_format($estimate->total_cents / 100, 2).' USD';

    $shared = (new EstimateSharedNotification($estimate, $this->company, 'https://example.test', 'Estimate', 'Hello'))->toMail(new AnonymousNotifiable);
    $answered = (new EstimateAnsweredNotification($email->fresh(), $this->company))->toMail(new AnonymousNotifiable);

    expect($shared->viewData['detailLine'])->toContain($amount)
        ->and(implode(' ', $answered->introLines))->toContain($amount);
    Livewire::test('pages::portal.estimate', ['company' => $this->company, 'token' => 'link'])->assertSee($amount)->assertDontSee('CAD');
});

it('labels a payment receipt with the payment\'s currency', function () {
    foreach ([['USD', '250.00 USD'], [null, '250.00 CAD']] as [$currency, $amount]) {
        $receipt = new CustomerReceipt(['receipt_no' => 'REC-1', 'amount_cents' => 25000, 'currency_code' => $currency]);
        $mail = (new PortalPaymentReceiptNotification($receipt, $this->company))->toMail($this->buyer);

        expect(implode(' ', $mail->introLines))->toContain($amount);
    }
});
