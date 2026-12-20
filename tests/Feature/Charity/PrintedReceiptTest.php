<?php

use App\Actions\Charity\SaveDonationReceipt;
use App\Enums\DonationReceiptStatus;
use App\Models\Company;
use App\Models\DonationReceipt;
use App\Services\Charity\DonationReceiptIssuer;
use App\Services\Charity\DonationReceiptPdfRenderer;
use Livewire\Livewire;

/*
 * An official receipt says the same thing whenever it is printed, and shows what
 * the CRA requires of one.
 */

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'charity',
        'legal_structure' => 'registered_charity',
        'charity_registration_number' => '123456789RR0001',
        'address_line1' => '5 Main St',
        'address_line2' => 'Suite 200',
        'address_city' => 'Halifax',
        'address_region' => 'NS',
        'address_postal_code' => 'B3H 1A1',
    ]);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** @param array<string, mixed> $data */
function printedReceiptIssued(array $data = []): DonationReceipt
{
    $receipt = app(SaveDonationReceipt::class)->handle($data + [
        'donor_name' => 'Jane Donor', 'gift_type' => 'cash', 'gift_date' => '2026-02-01', 'amount_cents' => 25000,
    ]);

    return app(DonationReceiptIssuer::class)->issue($receipt)->fresh();
}

function printedReceiptHtml(DonationReceipt $receipt): string
{
    return view('pdf.donations.receipt', app(DonationReceiptPdfRenderer::class)->data(test()->company->fresh(), $receipt->fresh()))->render();
}

function printedReceiptUrl(DonationReceipt $receipt): string
{
    return route('donation-receipts.print', ['company' => test()->company->slug, 'donationReceipt' => $receipt->id]);
}

it('prints the number and place a receipt was issued under after the settings change', function (?string $number) {
    $receipt = printedReceiptIssued();

    $this->company->update(['charity_registration_number' => $number, 'address_city' => 'Truro']);

    expect(printedReceiptHtml($receipt))->toContain('<strong>123456789RR0001</strong>')->toContain('Halifax, NS</div>');
    $this->get(printedReceiptUrl($receipt))->assertOk()->assertHeader('content-type', 'application/pdf');
})->with(['number cleared' => [null], 'number changed' => ['987654321RR0001']]);

it('prints the current number on a receipt issued before numbers were saved', function () {
    $receipt = DonationReceipt::factory()->issued()->create();

    expect($receipt->fresh()->charity_registration_number)->toBeNull()
        ->and(printedReceiptHtml($receipt))->toContain('<strong>123456789RR0001</strong>')->toContain('Halifax, NS</div>');
});

it('refuses to print a receipt that has no registration number at all, and says why', function () {
    $receipt = DonationReceipt::factory()->issued()->create();
    $this->company->update(['charity_registration_number' => null]);

    $this->get(printedReceiptUrl($receipt))->assertForbidden()->assertSee('This receipt can’t be printed');

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company->fresh(), 'donationReceipt' => $receipt])
        ->assertDontSeeHtml('donation-receipt-print-button')
        ->assertSee('This receipt can’t be printed');

    // Whatever sends or stores the file asks the same question.
    expect(fn () => app(DonationReceiptPdfRenderer::class)->raw($this->company->fresh(), $receipt->fresh()))->toThrow(RuntimeException::class);

    // A void receipt is kept for the record, marked CANCELLED.
    $receipt->forceFill(['status' => DonationReceiptStatus::Void])->save();
    $this->get(printedReceiptUrl($receipt))->assertOk();
});

it('gives a replacement the number on file when it is issued, not the one it replaces', function () {
    $original = printedReceiptIssued();
    $this->company->update(['charity_registration_number' => '987654321RR0001']);
    $this->company->refresh();

    $draft = app(DonationReceiptIssuer::class)->reissue($original);
    expect($draft->fresh()->charity_registration_number)->toBeNull();

    app(DonationReceiptIssuer::class)->issue($draft);

    expect(printedReceiptHtml($draft))->toContain('987654321RR0001')
        ->and(printedReceiptHtml($original))->toContain('123456789RR0001')->toContain('CANCELLED');
});

it('prints no place of issue when the organization has no city on file', function () {
    $this->company->update(['address_city' => null]);

    expect(printedReceiptHtml(printedReceiptIssued()))->not->toContain('Location receipt issued')->toContain('5 Main St, Suite 200, NS');
});

it('prints the whole address of the charity and the donor, and where the receipt was issued', function () {
    $html = printedReceiptHtml(printedReceiptIssued([
        'donor_line1' => '1 King St', 'donor_line2' => 'Apt 4', 'donor_city' => 'Boston', 'donor_region' => 'MA', 'donor_postal_code' => '02108', 'donor_country' => 'US',
    ]));

    expect($html)->toContain('5 Main St, Suite 200, Halifax, NS, B3H 1A1')
        ->toContain('Location receipt issued:</span> Halifax, NS')
        ->toContain('1 King St<br>')->toContain('Apt 4<br>')->toContain('Boston, MA')->toContain('United States');
});
