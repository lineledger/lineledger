<?php

use App\Actions\MasterData\SaveTaxAgency;
use App\Actions\Tax\SaveTaxReturn;
use App\Enums\BillType;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\JurisdictionCapability;
use App\Enums\OrganizationType;
use App\Enums\PredefinedRole;
use App\Enums\TaxReturnStatus;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Posting\BillPoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\TaxCalculator;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\GstQstReturn;
use App\Services\Tax\GstQstReturnCalculator;
use App\Services\Tax\TaxReturnFiler;
use App\Support\Reporting\ReportCatalog;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| Revenu Québec's GST/HST and QST return (FPZ-500)
|--------------------------------------------------------------------------
|
| A Québec company trades through Q1 2026: a GST + QST sale, an HST sale to
| Ontario, a credit memo, a GST + QST bill, a sale coded to Other Income and
| a sale in the next quarter. Expected lines for Q1 2026:
|
|   101  $1,000.00 + $500.00 − $100.00                 = $1,400.00
|   103  $50.00 + $65.00 (HST) − $5.00                 =   $110.00
|   106  $20.00                                        =    $20.00
|   109  = 113                                         =    $90.00
|   203  $99.75 − $9.98                                =    $89.77
|   206  $39.90                                        =    $39.90
|   209  = 213                                         =    $49.87
|   Balance to remit  $90.00 + $49.87                  =   $139.87
|
*/

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'QC')->create([
        'name' => 'Ateliers Montréal Inc.',
        'organization_type' => OrganizationType::Corporation->value,
    ]);
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Client Québec', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Fournisseur Québec', 'is_vendor' => true]);

    $this->sales = Account::query()->where('code', '4000')->firstOrFail();
    $this->otherIncome = Account::query()->where('code', '4900')->firstOrFail();
    $this->supplies = Account::query()->where('code', '6040')->firstOrFail();
    $this->misc = Account::query()->where('code', '6900')->firstOrFail();

    $this->gst = TaxCode::where('code', 'GST')->firstOrFail();
    $this->qst = TaxCode::where('code', 'QST-QC')->firstOrFail();
    $this->hstOn = TaxCode::where('code', 'HST-ON')->firstOrFail();

    $this->cra = $this->gst->agency;
    $this->rq = $this->qst->agency;
    $this->cra->update(['registration_number' => '123456789 RT 0001']);
    $this->rq->update(['registration_number' => '1234567890 TQ 0001']);

    $this->start = CarbonImmutable::parse('2026-01-01');
    $this->end = CarbonImmutable::parse('2026-03-31');
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * @param  list<array{0: int, 1: ?TaxCode, 2?: ?TaxCode}>  $lines  [net cents, tax code, second tax code]
 */
function fpzLines(array $lines, Account $account): array
{
    $calculator = app(TaxCalculator::class);

    return array_map(function (array $line, int $order) use ($calculator, $account) {
        [$net, $code] = $line;
        $second = $line[2] ?? null;
        $totals = $calculator->line('1', $net, $code, secondaryTaxCode: $second);

        return [
            'account_id' => $account->id,
            'description' => 'Line '.($order + 1),
            'quantity' => '1',
            'unit_price_cents' => $net,
            'tax_code_id' => $code?->id,
            'secondary_tax_code_id' => $second?->id,
            'line_subtotal_cents' => $totals['subtotal_cents'],
            'line_tax_cents' => $totals['tax_cents'],
            'secondary_tax_cents' => $totals['secondary_tax_cents'],
            'line_total_cents' => $totals['total_cents'],
            'line_order' => $order,
        ];
    }, $lines, array_keys($lines));
}

function fpzInvoice(string $date, array $lines, ?Account $account = null): Invoice
{
    $invoice = Invoice::create([
        'contact_id' => test()->customer->id,
        'invoice_no' => 'INV-'.uniqid(),
        'invoice_date' => $date,
        'due_date' => $date,
    ]);

    foreach (fpzLines($lines, $account ?? test()->sales) as $line) {
        $invoice->lines()->create($line);
    }

    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh();
}

function fpzBill(string $date, array $lines): Bill
{
    $bill = Bill::create([
        'contact_id' => test()->vendor->id,
        'bill_type' => BillType::Vendor->value,
        'bill_no' => 'B-'.uniqid(),
        'bill_date' => $date,
        'due_date' => $date,
    ]);

    foreach (fpzLines($lines, test()->supplies) as $line) {
        $bill->lines()->create($line);
    }

    app(BillPoster::class)->post($bill);

    return $bill->fresh();
}

/**
 * Post the Q1 2026 scenario described at the top of the file.
 */
function postFpzQuarter(): void
{
    $t = test();

    fpzInvoice('2026-01-15', [[100000, $t->gst, $t->qst]]);
    fpzInvoice('2026-02-10', [[50000, $t->hstOn]]);
    // Interest charged to a customer: Other Income, so not on line 101.
    fpzInvoice('2026-02-12', [[3000, null]], $t->otherIncome);

    $memo = CreditMemo::create([
        'contact_id' => $t->customer->id,
        'credit_memo_no' => 'CM-'.uniqid(),
        'credit_memo_date' => '2026-03-05',
    ]);
    foreach (fpzLines([[10000, $t->gst, $t->qst]], $t->sales) as $line) {
        $memo->lines()->create($line);
    }
    app(CreditMemoPoster::class)->post($memo);

    fpzBill('2026-02-20', [[40000, $t->gst, $t->qst]]);

    // The next quarter: not on this return.
    fpzInvoice('2026-04-02', [[20000, $t->gst, $t->qst]]);
}

function fpzReturn(): GstQstReturn
{
    $t = test();

    return app(GstQstReturnCalculator::class)->calculate($t->company, collect([$t->cra]), $t->rq, $t->start, $t->end);
}

it('works out every line of the return from the books', function () {
    postFpzQuarter();

    $lines = fpzReturn()->lines();

    expect($lines[101])->toBe(140000)
        ->and($lines[103])->toBe(11000)
        ->and($lines[104])->toBe(0)
        ->and($lines[105])->toBe(11000)
        ->and($lines[106])->toBe(2000)
        ->and($lines[107])->toBe(0)
        ->and($lines[108])->toBe(2000)
        ->and($lines[109])->toBe(9000)
        ->and($lines[112])->toBe(0)
        ->and($lines[113])->toBe(9000)
        ->and($lines[203])->toBe(8977)
        ->and($lines[205])->toBe(8977)
        ->and($lines[206])->toBe(3990)
        ->and($lines[208])->toBe(3990)
        ->and($lines[209])->toBe(4987)
        ->and($lines[213])->toBe(4987)
        ->and(fpzReturn()->balanceCents())->toBe(13987);
});

it('takes typed instalments, rebates and adjustments into the arithmetic', function () {
    postFpzQuarter();

    $return = fpzReturn();
    $typed = [104 => 500, 107 => 200, 110 => 3000, 111 => 1000, 204 => 0, 207 => 990, 210 => 1000, 211 => 0];
    $lines = $return->lines($typed);

    expect($lines[105])->toBe(11500)
        ->and($lines[108])->toBe(2200)
        ->and($lines[109])->toBe(9300)
        ->and($lines[112])->toBe(4000)
        ->and($lines[113])->toBe(5300)
        ->and($lines[208])->toBe(4980)
        ->and($lines[209])->toBe(3997)
        ->and($lines[212])->toBe(1000)
        ->and($lines[213])->toBe(2997)
        ->and($return->balanceCents($typed))->toBe(8297)
        ->and($return->rebatesTooLarge($typed))->toBe([]);

    $boxes = collect($return->boxes($typed))->keyBy('key');

    expect($boxes['101']['cents'])->toBe(140000)
        ->and($boxes['111']['cents'])->toBe(1000)
        ->and($boxes['remit']['cents'])->toBe(8297)
        ->and($boxes['refund']['cents'])->toBe(0);
});

it('claims a refund when the credits are larger than the tax collectible', function () {
    postFpzQuarter();
    fpzBill('2026-03-20', [[1000000, $this->gst, $this->qst]]);

    $return = fpzReturn();
    $lines = $return->lines();

    // ITC $20.00 + $500.00; ITR $39.90 + $997.50.
    expect($lines[106])->toBe(52000)
        ->and($lines[113])->toBe(-41000)
        ->and($lines[206])->toBe(103740)
        ->and($lines[213])->toBe(-94763)
        ->and($return->balanceCents())->toBe(-135763);

    $boxes = collect($return->boxes())->keyBy('key');

    expect($boxes['refund']['cents'])->toBe(135763)
        ->and($boxes['remit']['cents'])->toBe(0);

    // A rebate can only reduce a positive net tax.
    expect($return->rebatesTooLarge([111 => 100]))->toBe([111]);
});

it('takes an agency’s lines from the tax return saved for the period, adjustments on 104 and 107', function () {
    postFpzQuarter();

    $draft = app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->cra->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'adjustments' => [
            // A bad debt recovered, and the 50% of meals and entertainment.
            ['kind' => 'collected', 'account_id' => $this->misc->id, 'amount_cents' => 1200],
            ['kind' => 'paid', 'account_id' => $this->misc->id, 'amount_cents' => -300],
            ['kind' => 'other', 'account_id' => $this->misc->id, 'amount_cents' => -200],
        ],
    ]);

    $return = fpzReturn();
    $lines = $return->lines([104 => 99999, 107 => 99999, 204 => 700]);

    expect($lines[103])->toBe(11000)
        ->and($lines[104])->toBe(1500)
        ->and($lines[106])->toBe(2000)
        ->and($lines[107])->toBe(200)
        ->and($lines[109])->toBe(10300)
        ->and($lines[109])->toBe($draft->fresh()->net_cents)
        // The QST has no saved return, so its adjustments are still typed.
        ->and($lines[204])->toBe(700)
        ->and($return->isTyped(104))->toBeFalse()
        ->and($return->isTyped(110))->toBeTrue()
        ->and($return->isTyped(204))->toBeTrue()
        ->and($return->gst->returns[0]->id)->toBe($draft->id);

    // Filed, the return gives the same lines, as filed.
    $this->actingAs(User::factory()->create());
    app(TaxReturnFiler::class)->file($draft);

    expect($draft->fresh()->status)->toBe(TaxReturnStatus::Filed)
        ->and(fpzReturn()->lines())->toMatchArray([103 => 11000, 104 => 1500, 106 => 2000, 107 => 200, 109 => 10300, 113 => 10300]);
});

it('leaves off what the saved return leaves off', function () {
    postFpzQuarter();

    $hstLine = app(ReportCalculator::class)
        ->salesTaxLines($this->cra, $this->start, $this->end)
        ->firstWhere('amount_cents', 6500);

    app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->cra->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'excluded_journal_line_ids' => [$hstLine['journal_line_id']],
    ]);

    expect(fpzReturn()->lines()[103])->toBe(4500);
});

it('ignores a tax return for another period or a void one', function () {
    postFpzQuarter();

    $return = app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->cra->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-02-28',
        'adjustments' => [['kind' => 'collected', 'account_id' => $this->misc->id, 'amount_cents' => 1200]],
    ]);

    expect(fpzReturn()->gst->fromSavedReturns())->toBeFalse();

    $return->update(['period_end' => '2026-03-31', 'status' => TaxReturnStatus::Void]);

    expect(fpzReturn()->gst->fromSavedReturns())->toBeFalse()
        ->and(fpzReturn()->lines()[104])->toBe(0);
});

it('finds the GST/HST and QST agencies on its own', function () {
    $calculator = app(GstQstReturnCalculator::class);

    expect($calculator->defaultQstAgency($this->company)?->id)->toBe($this->rq->id)
        ->and($calculator->defaultGstAgencies($this->company, $this->rq)->pluck('id')->all())->toBe([$this->cra->id]);

    // Renamed, the CRA agency is still found by its GST/HST payable account,
    // and never taken for the QST agency.
    $this->cra->update(['name' => 'Revenu Québec']);
    $this->rq->update(['name' => 'Revenu Québec — TVQ']);

    expect($calculator->defaultQstAgency($this->company)?->id)->toBe($this->rq->id)
        ->and($calculator->defaultGstAgencies($this->company, $this->rq)->pluck('id')->all())->toBe([$this->cra->id]);
});

it('counts the HST of a second GST/HST agency on lines 103 and 106', function () {
    $hstAgency = app(SaveTaxAgency::class)->handle([
        'name' => 'CRA — HST',
        'payable_account_name' => 'HST Payable',
        'is_active' => true,
    ]);
    $this->hstOn->update(['agency_id' => $hstAgency->id]);

    postFpzQuarter();

    $lines = app(GstQstReturnCalculator::class)
        ->calculate($this->company, collect([$this->cra, $hstAgency]), $this->rq, $this->start, $this->end)
        ->lines();

    expect($lines[103])->toBe(11000)
        ->and($lines[113])->toBe(9000);
});

it('shows the return on the report page', function () {
    postFpzQuarter();

    $this->actingAs(actAsCompanyOwner($this->company))
        ->get(route('reports.gst-qst-return', ['company' => $this->company->slug, 'start' => '2026-01-01', 'end' => '2026-03-31']))
        ->assertOk()
        ->assertSee('GST/HST and QST Return (FPZ-500)')
        ->assertSee('123456789 RT 0001')
        ->assertSee('1234567890 TQ 0001')
        ->assertSee('2026-01-01 to 2026-03-31')
        ->assertSee('GST/HST collectible')
        ->assertSee('$1,400.00')
        ->assertSee('$110.00')
        ->assertSee('$89.77')
        ->assertSee('$139.87')
        ->assertSee('Balance to remit')
        ->assertSee('You owe Revenu Québec $139.87 for this period.')
        ->assertSee('This is the regular method.')
        ->assertSeeHtml('data-test="fpz-input-110"');
});

it('defaults to the last complete quarter and finishes the calculation with typed amounts', function () {
    $this->travelTo(CarbonImmutable::parse('2026-05-12 10:00', 'America/Toronto'));
    $this->company->update(['timezone' => 'America/Toronto']);
    postFpzQuarter();

    Livewire::actingAs(actAsCompanyOwner($this->company))
        ->test('pages::reports.gst-qst-return', ['company' => $this->company])
        ->assertSet('startDate', '2026-01-01')
        ->assertSet('endDate', '2026-03-31')
        ->assertSet('qstAgencyId', $this->rq->id)
        ->assertSet('gstAgencyIds', [$this->cra->id])
        ->set('entered.110', '30.00')
        ->set('entered.210', '10')
        ->assertHasNoErrors()
        ->assertSee('$60.00')
        ->assertSee('$39.87')
        ->assertSee('You owe Revenu Québec $99.87 for this period.')
        ->set('entered.111', '-5')
        ->assertHasErrors('entered.111')
        ->call('useQuarter', 0)
        ->assertSet('startDate', '2026-04-01')
        ->assertSet('endDate', '2026-06-30');
});

it('says when the refund is due to you', function () {
    postFpzQuarter();
    fpzBill('2026-03-20', [[1000000, $this->gst, $this->qst]]);

    Livewire::actingAs(actAsCompanyOwner($this->company))
        ->test('pages::reports.gst-qst-return', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31')
        ->assertSee('Revenu Québec owes you $1,357.63 for this period.')
        ->set('entered.111', '100')
        ->assertSeeHtml('data-test="fpz-rebate-111"');
});

it('exports the lines as CSV', function () {
    postFpzQuarter();

    Livewire::actingAs(actAsCompanyOwner($this->company))
        ->test('pages::reports.gst-qst-return', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31')
        ->call('exportCsv')
        ->assertFileDownloaded('gst-qst-return-2026-01-01-2026-03-31.csv');
});

it('warns when the GST/HST and QST agencies share a payable account', function () {
    $this->rq->update(['payable_account_id' => $this->cra->payable_account_id]);

    Livewire::actingAs(actAsCompanyOwner($this->company))
        ->test('pages::reports.gst-qst-return', ['company' => $this->company])
        ->assertSeeHtml('data-test="fpz-shared-account"')
        ->assertDontSeeHtml('data-test="fpz-header"');
});

it('warns a charity that the page uses the regular method', function () {
    $this->company->update(['organization_type' => OrganizationType::Charity->value]);

    Livewire::actingAs(actAsCompanyOwner($this->company))
        ->test('pages::reports.gst-qst-return', ['company' => $this->company->fresh()])
        ->assertSeeHtml('data-test="fpz-charity"');
});

it('lists the return for a Québec organization only', function () {
    $user = User::factory()->create();
    $this->company->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    $ontario = Company::factory()->forCountry(Country::Canada, 'ON')->create();
    $ontario->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    $uk = Company::factory()->forCountry(Country::UnitedKingdom, 'ENG')->create();
    $uk->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    expect(array_keys(ReportCatalog::flatten($this->company, $user)))->toContain('reports.gst-qst-return')
        ->and(array_keys(ReportCatalog::flatten($ontario, $user)))->not->toContain('reports.gst-qst-return')
        ->and(array_keys(ReportCatalog::flatten($uk, $user)))->not->toContain('reports.gst-qst-return')
        ->and($this->company->supports(JurisdictionCapability::GstQstReturn))->toBeTrue()
        ->and($ontario->supports(JurisdictionCapability::GstQstReturn))->toBeFalse()
        ->and($uk->supports(JurisdictionCapability::GstQstReturn))->toBeFalse();
});

it('refuses the return to an organization outside Québec', function (Country $country, ?string $region) {
    $user = User::factory()->create();
    $other = Company::factory()->forCountry($country, $region)->create();
    $other->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $other);

    $this->actingAs($user)
        ->get(route('reports.gst-qst-return', ['company' => $other->slug]))
        ->assertForbidden();
})->with([
    'Ontario' => [Country::Canada, 'ON'],
    'British Columbia' => [Country::Canada, 'BC'],
    'United Kingdom' => [Country::UnitedKingdom, 'ENG'],
    'United States' => [Country::UnitedStates, 'NY'],
]);

it('refuses the return to a member without access to sales tax returns', function () {
    $member = predefinedRoleMember($this->company, PredefinedRole::Sales);

    $this->actingAs($member)
        ->get(route('reports.gst-qst-return', ['company' => $this->company->slug]))
        ->assertForbidden();

    $bookkeeper = predefinedRoleMember($this->company, PredefinedRole::Bookkeeper);

    $this->actingAs($bookkeeper)
        ->get(route('reports.gst-qst-return', ['company' => $this->company->slug]))
        ->assertOk();
});

it('shows the return in French', function () {
    postFpzQuarter();

    $user = User::factory()->create(['locale' => 'fr']);
    $this->company->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    $this->actingAs($user)
        ->get(route('reports.gst-qst-return', ['company' => $this->company->slug, 'start' => '2026-01-01', 'end' => '2026-03-31']))
        ->assertOk()
        ->assertSee('Déclaration de la TPS/TVH et de la TVQ (FPZ-500)')
        ->assertSee('TPS/TVH exigible')
        ->assertSee('TVQ exigible')
        ->assertSee('Crédits de taxe sur les intrants (CTI)')
        ->assertSee('Remboursements de la taxe sur les intrants (RTI)')
        ->assertSee('Remboursement demandé')
        ->assertSee('Solde à remettre')
        ->assertSee('Du 2026-01-01 au 2026-03-31')
        ->assertDontSee('Balance to remit');
});
