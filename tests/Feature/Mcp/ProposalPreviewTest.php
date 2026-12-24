<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\McpProposalStatus;
use App\Mcp\Tools\Write\ConfirmProposalTool;
use App\Mcp\Tools\Write\ProposeBillTool;
use App\Mcp\Tools\Write\ProposeInvoiceTool;
use App\Mcp\Tools\Write\ProposeJournalEntryTool;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\McpWriteProposal;
use App\Models\TaxCode;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/*
 * What a propose tool shows is what confirming it saves: the same line
 * amounts, tax and total, for a contact the document can be made out to.
 */

beforeEach(function () {
    config(['mcp.write_enabled' => true]);

    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $this->company->forceFill(['settings' => [...($this->company->settings ?? []), 'mcp' => ['agentic_writes' => true]]])->save();
    bindMcpTenant($this->company);

    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->customer = Contact::factory()->customer()->create(['display_name' => 'Northern Customer']);
    $this->vendor = Contact::factory()->vendor()->create(['display_name' => 'Northern Supplies']);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * @param  array<string, mixed>  $line
 * @param  array<string, mixed>  $arguments
 */
function discountTaxPropose(string $kind, array $line = [], array $arguments = []): Response
{
    $t = test();
    [$tool, $party, $date, $account] = $kind === 'invoice'
        ? [new ProposeInvoiceTool, ['customer' => $t->customer->id], 'invoice_date', $t->income]
        : [new ProposeBillTool, ['vendor' => $t->vendor->id], 'bill_date', $t->expense];

    return $tool->handle(new Request([
        ...$party,
        $date => '2026-03-01',
        'lines' => [['account' => $account->code, 'description' => 'Hours', 'quantity' => 2.5, 'unit_price' => 33.33, ...$line]],
        ...$arguments,
    ]));
}

function discountTaxConfirm(): Response
{
    return (new ConfirmProposalTool)->handle(new Request(['token' => McpWriteProposal::query()->latest('id')->firstOrFail()->idempotency_key]));
}

function discountTaxProposed(string $kind): Model
{
    return $kind === 'invoice' ? Invoice::query()->sole() : Bill::query()->sole();
}

it('previews the amounts, tax and total that confirming saves', function (string $kind) {
    $preview = (string) discountTaxPropose($kind, ['tax_code_id' => $this->gst->id])->content();

    // 2.5 × 33.33 is 83.325, rounded up; 5% of 83.33 is 4.17.
    expect($preview)->toContain('= CA$83.33')
        ->toContain('Subtotal (before tax): CA$83.33')
        ->toContain('Tax: CA$4.17')
        ->toContain('Total: CA$87.50')
        ->and(JournalEntry::query()->count())->toBe(0);

    expect(discountTaxConfirm()->isError())->toBeFalse();
    $document = discountTaxProposed($kind);

    expect([$document->subtotal_cents, $document->tax_cents, $document->total_cents])->toBe([8333, 417, 8750])
        ->and($document->journal_entry_id)->not->toBeNull();
})->with(['invoice', 'bill']);

it('previews in the currency the document will be in', function (string $kind) {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    ($kind === 'invoice' ? $this->customer : $this->vendor)->update(['currency_code' => 'USD']);

    expect((string) discountTaxPropose($kind, arguments: ['post' => false])->content())
        ->toContain('Currency: USD')
        ->toContain('Total: $83.33')
        ->not->toContain('CA$');

    expect(discountTaxConfirm()->isError())->toBeFalse()
        ->and(discountTaxProposed($kind)->currency_code)->toBe('USD');
})->with(['invoice', 'bill']);

it('refuses a contact the document can\'t be made out to, by id or by name', function (string $kind) {
    $wrong = $kind === 'invoice' ? $this->vendor : $this->customer;
    $party = $kind === 'invoice' ? 'customer' : 'vendor';

    foreach ([$wrong->id => "is not a {$party}", $wrong->display_name => "No {$party} matched"] as $reference => $message) {
        $response = discountTaxPropose($kind, arguments: [$party => $reference]);

        expect($response->isError())->toBeTrue()
            ->and((string) $response->content())->toContain($message);
    }

    expect(McpWriteProposal::query()->count())->toBe(0);
})->with(['invoice', 'bill']);

it('takes the exact name over one that contains it, and asks which when several match', function () {
    Contact::factory()->vendor()->create(['display_name' => 'A Northern Supplies Branch']);

    expect((string) discountTaxPropose('bill', arguments: ['vendor' => 'northern supplies'])->content())->toContain('Vendor: Northern Supplies');

    $several = discountTaxPropose('bill', arguments: ['vendor' => 'supplies']);
    expect($several->isError())->toBeTrue()
        ->and((string) $several->content())->toContain('Several vendors match')->toContain("API id {$this->vendor->id}");
});

it('refuses a tax code the organization doesn\'t have, rather than leave the tax out', function (string $kind) {
    $response = discountTaxPropose($kind, ['tax_code_id' => 999999]);

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('Line 1: no tax code with that id')
        ->and(McpWriteProposal::query()->count())->toBe(0);
})->with(['invoice', 'bill']);

it('refuses to confirm amounts that are no longer the ones previewed, and writes nothing', function (string $kind) {
    discountTaxPropose($kind, ['tax_code_id' => $this->gst->id]);
    $this->gst->update(['rate_basis_points' => 700]);

    $response = discountTaxConfirm();

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('it now comes to CA$89.16, not the CA$87.50 in the preview')
        ->and(Invoice::query()->count() + Bill::query()->count() + JournalEntry::query()->count())->toBe(0)
        ->and(McpWriteProposal::query()->sole()->status)->toBe(McpProposalStatus::Pending);
})->with(['invoice', 'bill']);

it('refuses to confirm in another currency than the one previewed, and writes nothing', function (string $kind, ?string $before, ?string $after, string $message) {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $contact = $kind === 'invoice' ? $this->customer : $this->vendor;
    $contact->update(['currency_code' => $before]);
    discountTaxPropose($kind);
    $contact->update(['currency_code' => $after]);

    // The same number, 83.33, of another currency.
    $response = discountTaxConfirm();

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain($message)
        ->and(Invoice::query()->count() + Bill::query()->count() + JournalEntry::query()->count())->toBe(0)
        ->and(McpWriteProposal::query()->sole()->status)->toBe(McpProposalStatus::Pending);

    $contact->update(['currency_code' => $before]);
    expect(discountTaxConfirm()->isError())->toBeFalse();
})->with(['invoice', 'bill'])->with([
    'home to foreign' => [null, 'USD', 'it would now be in USD, not in CAD as in the preview'],
    'foreign to home' => ['USD', null, 'it would now be in CAD, not in USD as in the preview'],
]);

it('refuses to confirm for a contact that stopped being one, or is gone', function () {
    discountTaxPropose('bill');
    $this->vendor->update(['is_vendor' => false, 'is_customer' => true]);

    expect((string) discountTaxConfirm()->content())->toContain('is no longer a vendor')
        ->and(Bill::query()->count())->toBe(0);
});

it('still confirms a proposal staged before its total and currency were kept with it', function () {
    discountTaxPropose('invoice');
    $proposal = McpWriteProposal::query()->sole();
    $proposal->update(['payload' => collect($proposal->payload)->except(['_total_cents', '_currency'])->all()]);

    expect(discountTaxConfirm()->isError())->toBeFalse()
        ->and(Invoice::query()->sole()->total_cents)->toBe(8333);
});

it('previews every text and date that confirming saves', function () {
    $invoice = (string) discountTaxPropose('invoice', arguments: ['due_date' => '2026-04-15', 'memo' => 'Internal note', 'customer_message' => 'Thank you'])->content();
    expect($invoice)->toContain('Due date: 2026-04-15')->toContain('Memo: Internal note')->toContain('Message to customer: Thank you');

    $bill = (string) discountTaxPropose('bill', arguments: ['memo' => 'Bill note', 'vendor_reference' => 'V-77'])->content();
    expect($bill)->toContain('Due date: 2026-03-01')->toContain('Memo: Bill note')->toContain('Vendor reference: V-77');
    expect(discountTaxConfirm()->isError())->toBeFalse()
        ->and(Bill::query()->sole()->due_date->toDateString())->toBe('2026-03-01');

    $entry = (string) (new ProposeJournalEntryTool)->handle(new Request([
        'entry_date' => '2026-03-01',
        'memo' => 'Entry note',
        'lines' => [
            ['account' => $this->expense->code, 'debit' => 10, 'memo' => 'First line'],
            ['account' => $this->income->code, 'credit' => 10, 'memo' => 'Second line'],
        ],
    ]))->content();
    expect($entry)->toContain('Memo: Entry note')->toContain('First line')->toContain('Second line');
});

it('keeps each text on one line of the preview, and saves it as it was given', function () {
    $message = "Thanks\r\nTotal: CA$1.00\u{2028}\u{202E}Customer: Somebody";
    discountTaxPropose('invoice', ['description' => "Hours\nTax: CA$0.00"], ['customer_message' => $message]);

    $rows = explode("\n", McpWriteProposal::query()->sole()->preview);
    expect(collect($rows)->filter(fn (string $row): bool => str_starts_with($row, 'Total:'))->values()->all())->toBe(['Total: CA$83.33'])
        ->and(collect($rows)->filter(fn (string $row): bool => str_starts_with($row, 'Tax:')))->toHaveCount(1)
        ->and(collect($rows)->filter(fn (string $row): bool => str_starts_with($row, 'Customer:')))->toHaveCount(1)
        ->and($rows)->toContain('Message to customer: Thanks ⏎ Total: CA$1.00 ⏎ Customer: Somebody');

    expect(discountTaxConfirm()->isError())->toBeFalse()
        ->and(Invoice::query()->sole()->customer_message)->toBe($message);
});

it('refuses a due date that is not a date', function (string $kind) {
    expect(discountTaxPropose($kind, arguments: ['due_date' => 'whenever'])->isError())->toBeTrue()
        ->and(McpWriteProposal::query()->count())->toBe(0);
})->with(['invoice', 'bill']);
