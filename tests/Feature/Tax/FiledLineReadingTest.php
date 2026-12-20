<?php

use App\Actions\Banking\SaveCheque;
use App\Enums\AccountSubtype;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnLine;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\TaxReturnFiler;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * What a filed return counted a line as is settled. The report reads the line
 * the same way, and its void gives back what was claimed, even where the line
 * would be read differently today.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['address_region' => 'BC']);
    app()->instance('current_company', $this->company);

    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->agency = $this->gst->agency;
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    // 500.00 to the agency and 12.34 of interest, in February.
    $this->cheque = app(SaveCheque::class)->handle([
        'bank_account_id' => $this->bank->id, 'cheque_no' => '41', 'cheque_date' => '2026-02-10', 'payee_name' => 'Receiver General',
        'lines' => [
            ['account_id' => $this->agency->payable_account_id, 'description' => 'GST', 'amount_cents' => 50000],
            ['account_id' => $this->expense->id, 'description' => 'Interest', 'amount_cents' => 1234],
        ],
    ]);
    $this->entry = app(ChequePoster::class)->post($this->cheque);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** The first quarter, filed by an earlier version that counted the line as an input tax credit. */
function filedLineCountedAsItc(JournalEntry $entry): TaxReturn
{
    $agency = test()->agency;
    $line = $entry->lines()->where('account_id', $agency->payable_account_id)->firstOrFail();
    $return = TaxReturn::create([
        'tax_agency_id' => $agency->id, 'tax_return_no' => 'TR-Q1', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31',
        'status' => TaxReturnStatus::Filed, 'paid_cents' => 50000, 'net_cents' => -50000, 'filed_at' => now(),
    ]);
    $return->lines()->create([
        'journal_line_id' => $line->id, 'journal_entry_id' => $entry->id, 'bucket' => 'paid', 'amount_cents' => 50000,
        'entry_no' => $entry->entry_no, 'entry_date' => '2026-02-10', 'source_type' => Cheque::class, 'source_id' => $entry->source_id, 'doc_label' => 'Cheque 41',
    ]);

    return $return;
}

/** @return array<string, list<int>> the agency's lines of a quarter, by bucket */
function filedLineReading(string $start, string $end, ?TaxAgency $agency = null): array
{
    return app(ReportCalculator::class)
        ->salesTaxLines($agency ?? test()->agency, CarbonImmutable::parse($start), CarbonImmutable::parse($end))
        ->groupBy('bucket')
        ->map(fn ($lines): array => $lines->pluck('amount_cents')->map(fn ($cents): int => (int) $cents)->all())
        ->all();
}

it('gives back what a filed return claimed when the entry is voided later', function () {
    expect(filedLineReading('2026-01-01', '2026-03-31'))->toBe(['payment' => [50000]]);

    $return = filedLineCountedAsItc($this->entry);
    app(ChequePoster::class)->void($this->cheque->fresh(), CarbonImmutable::parse('2026-04-15'));

    expect(filedLineReading('2026-01-01', '2026-03-31'))->toBe(['paid' => [50000]])
        ->and(filedLineReading('2026-04-01', '2026-06-30'))->toBe(['paid' => [-50000]]);

    // Once the filing is voided nothing is settled, and both read as they would now.
    app(TaxReturnFiler::class)->void($return, 'Claimed a payment');

    expect(filedLineReading('2026-01-01', '2026-03-31'))->toBe(['payment' => [50000]])
        ->and(filedLineReading('2026-04-01', '2026-06-30'))->toBe(['payment' => [-50000]]);
});

it('gives back only the line the return counted', function () {
    // The return left the second 500.00 off.
    $entry = JournalEntry::create(['entry_no' => 'JE-TWO', 'entry_date' => '2026-02-20', 'memo' => 'Two lines']);

    foreach ([[$this->agency->payable_account_id, 50000, 0], [$this->agency->payable_account_id, 30000, 0], [$this->bank->id, 0, 80000]] as $i => [$account, $debit, $credit]) {
        $entry->lines()->create(['account_id' => $account, 'debit_cents' => $debit, 'credit_cents' => $credit, 'line_order' => $i]);
    }

    $entry = app(JournalPoster::class)->post($entry->refresh());
    filedLineCountedAsItc($entry);
    app(JournalPoster::class)->void($entry->fresh(), CarbonImmutable::parse('2026-04-15'));

    expect(filedLineReading('2026-04-01', '2026-06-30'))->toBe(['paid' => [-50000], 'payment' => [-30000]]);
});

it('refuses to change an entry the filed return counted, whatever its lines read as now', function () {
    filedLineCountedAsItc($this->entry);
    $edit = fn (string $date) => DB::transaction(fn () => app(ChequePoster::class)->repost(app(SaveCheque::class)->handle([
        'bank_account_id' => $this->bank->id, 'cheque_no' => '41', 'cheque_date' => $date, 'payee_name' => 'Receiver General',
        'lines' => [['account_id' => $this->agency->payable_account_id, 'description' => 'GST', 'amount_cents' => 40000]],
    ], $this->cheque->fresh())));

    expect(fn () => $edit('2026-02-10'))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => $edit('2026-04-10'))->toThrow(TaxPeriodFiledException::class)
        ->and(TaxReturnLine::query()->sole()->journal_line_id)->not->toBeNull();
});

it('refuses it too when another agency that has not filed shares the payable account', function () {
    filedLineCountedAsItc($this->entry);
    TaxAgency::create(['name' => 'Another agency', 'payable_account_id' => $this->agency->payable_account_id, 'is_active' => true]);

    expect(fn () => app(JournalPoster::class)->ensureTaxNotFiled($this->entry->fresh()))->toThrow(TaxPeriodFiledException::class);
});
