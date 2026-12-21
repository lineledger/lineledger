<?php

use App\Actions\Charity\SaveDonationReceipt;
use App\Enums\DonationReceiptStatus;
use App\Models\Company;
use App\Models\DonationReceipt;
use App\Services\Charity\DonationReceiptIssuer;
use App\Services\Charity\DonationReceiptPdfRenderer;
use Livewire\Livewire;

/*
 * A receipt that describes an advantage but takes nothing off the gift for it:
 * editing a draft used to set the advantage to zero and leave its description.
 */

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'charity',
        'charity_registration_number' => '123456789RR0001',
        'features_fundraising' => true,
        'fiscal_year_start_month' => 1,
    ]);
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function receiptAdvantageCheckReceipt(int $advantage, ?string $description, DonationReceiptStatus $status = DonationReceiptStatus::Draft): DonationReceipt
{
    $receipt = app(SaveDonationReceipt::class)->handle([
        'donor_name' => 'Jane Donor',
        'gift_type' => 'cash',
        'gift_date' => '2026-03-01',
        'amount_cents' => 25000,
        'advantage_cents' => $advantage,
        'advantage_description' => $description,
    ]);
    $receipt->forceFill(['status' => $status])->save();

    return $receipt;
}

it('does not issue a receipt whose advantage has a description but no value', function () {
    $receipt = receiptAdvantageCheckReceipt(0, 'Gala dinner');

    expect(fn () => app(DonationReceiptIssuer::class)->issue($receipt))->toThrow(InvalidArgumentException::class, 'describes an advantage but gives it no value');

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->assertSeeHtml('donation-receipt-check-advantage')
        ->assertSee('Gala dinner');

    Livewire::test('pages::donation-receipts.form', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->set('advantage', '60.00')
        ->call('save')
        ->assertHasNoErrors();
    app(DonationReceiptIssuer::class)->issue($receipt->fresh());

    expect($receipt->fresh()->eligible_amount_cents)->toBe(19000)
        ->and($receipt->fresh()->status)->toBe(DonationReceiptStatus::Issued);
});

it('does not issue a receipt for more than the gift', function () {
    $receipt = receiptAdvantageCheckReceipt(-5000, null);

    expect(fn () => app(DonationReceiptIssuer::class)->issue($receipt))->toThrow(InvalidArgumentException::class)
        ->and($receipt->fresh()->status)->toBe(DonationReceiptStatus::Draft);
});

it('lists the receipts whose advantage to check', function () {
    $issued = receiptAdvantageCheckReceipt(0, 'Gala dinner', DonationReceiptStatus::Issued);
    $draft = receiptAdvantageCheckReceipt(0, 'Golf');
    $void = receiptAdvantageCheckReceipt(0, 'Auction item', DonationReceiptStatus::Void);
    $valued = receiptAdvantageCheckReceipt(6000, 'Gala dinner', DonationReceiptStatus::Issued);
    $none = receiptAdvantageCheckReceipt(0, null, DonationReceiptStatus::Issued);
    $blank = receiptAdvantageCheckReceipt(0, '', DonationReceiptStatus::Issued);

    Livewire::test('pages::donation-receipts.index', ['company' => $this->company])
        ->assertDontSeeHtml('check-advantage-note')
        ->set('status', 'check_advantage')
        ->assertSeeHtml('check-advantage-note')
        ->assertSee([$issued->receipt_no, $draft->receipt_no])
        ->assertDontSee([$void->receipt_no, $valued->receipt_no, $none->receipt_no, $blank->receipt_no])
        ->set('status', DonationReceiptStatus::Issued->value)
        ->assertSee([$issued->receipt_no, $valued->receipt_no])
        ->assertDontSee($draft->receipt_no);
});

it('leaves an issued receipt as it is, and says to check it', function () {
    $receipt = receiptAdvantageCheckReceipt(0, 'Gala dinner', DonationReceiptStatus::Issued);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->assertSeeHtml('donation-receipt-check-advantage')
        ->assertSee('so it may state too much');

    expect($receipt->fresh()->eligible_amount_cents)->toBe(25000);
});

it('prints the number of the receipt a replacement replaces', function () {
    $original = receiptAdvantageCheckReceipt(0, null, DonationReceiptStatus::Issued);
    $replacement = app(DonationReceiptIssuer::class)->reissue($original);
    app(DonationReceiptIssuer::class)->issue($replacement);

    $print = fn (DonationReceipt $receipt): string => view('pdf.donations.receipt', app(DonationReceiptPdfRenderer::class)->data($this->company, $receipt->fresh()))->render();

    expect($print($replacement))->toContain('This receipt cancels and replaces receipt number '.$original->receipt_no)
        ->and($print($original))->toContain('CANCELLED')->not->toContain('cancels and replaces');
});
