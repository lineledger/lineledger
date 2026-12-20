<?php

use App\Enums\Country;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\Item;
use App\Models\OpeningBalanceRow;
use App\Models\OpeningBalanceState;
use App\Services\OpeningBalances\Importers\DepositsInTransitCsvImporter;
use App\Services\OpeningBalances\Importers\FixedAssetsCompanyImporter;
use App\Services\OpeningBalances\Importers\InventoryOpeningBalanceCompanyImporter;
use App\Services\OpeningBalances\Importers\OpeningCustomerBalancesCsvImporter;
use App\Services\OpeningBalances\Importers\OpeningTrialBalanceCsvImporter;
use App\Services\OpeningBalances\Importers\OpeningVendorBalancesCsvImporter;
use App\Services\OpeningBalances\Importers\OutstandingChequesCsvImporter;

beforeEach(function () {
    $this->useCompany = function (Country $country = Country::Canada): Company {
        $this->company = Company::factory()->create(['address_country' => $country->value, 'address_region' => null]);
        app()->instance('current_company', $this->company);
        $this->state = OpeningBalanceState::create(['company_id' => $this->company->id, 'as_of_date' => '2026-06-30']);

        return $this->company;
    };

    ($this->useCompany)();

    $this->csv = function (string $contents): string {
        $path = tempnam(sys_get_temp_dir(), 'opening-csv-').'.csv';
        file_put_contents($path, $contents);

        return $path;
    };

    $this->preview = fn (string $importer, string $contents) => app($importer)->previewForCompany(($this->csv)($contents), $this->company);
    $this->commit = fn (string $importer, string $contents) => app($importer)->commitForCompany(($this->csv)($contents), $this->company);
    $this->target = fn (string $code): ?OpeningBalanceRow => OpeningBalanceRow::query()->where('account_id', Account::query()->where('code', $code)->value('id'))->first();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('imports a trial balance written with decimal commas', function () {
    $result = ($this->commit)(OpeningTrialBalanceCsvImporter::class, "account_code,debit,credit\n1000,\"12500,00\",\n1300,\"1,250\",\n3000,,\"12501,25\"\n");

    // Next to 12500,00 the 1,250 is one and a quarter, not twelve hundred and fifty.
    expect($result->errors)->toBe([])
        ->and($result->summary['total_debit_cents'])->toBe(1250125)
        ->and($result->summary['imbalance_cents'])->toBe(0)
        ->and(($this->target)('1000')->debit_cents)->toBe(1250000)
        ->and(($this->target)('1300')->debit_cents)->toBe(125);
});

it('reports a trial balance amount it cannot read, or a negative one, and keeps the target the account had', function (string $credit, string $message) {
    ($this->commit)(OpeningTrialBalanceCsvImporter::class, "account_code,debit,credit\n1000,10000.00,\n2700,,2350.00\n3000,,7650.00\n");

    $result = ($this->commit)(OpeningTrialBalanceCsvImporter::class, "account_code,debit,credit\n1000,500.00,\n2700,,\"{$credit}\"\n3000,,500.00\n");

    expect($result->errors)->toBe([['row' => 3, 'message' => $message]])
        ->and(collect($result->previewRows)->pluck('action')->all())->toBe(['update', 'update'])
        ->and(($this->target)('2700')->credit_cents)->toBe(235000)
        ->and(($this->target)('1000')->debit_cents)->toBe(1000000);
})->with([
    'unreadable' => ['2,35O.00', "Could not read credit '2,35O.00' as a number."],
    'brackets' => ['(2,350.00)', 'negative amounts are not allowed — put the value in the other column.'],
]);

it('still skips the zeros of a trial balance saved in an accounting format', function () {
    $result = ($this->commit)(OpeningTrialBalanceCsvImporter::class, "account_code,debit,credit\n1000,\" \$ 500.00 \",\" \$ -   \"\n1300, -   , -   \n3000,,500.00\n");

    expect($result->errors)->toBe([])
        ->and(($this->target)('1000')->debit_cents)->toBe(50000)
        ->and(($this->target)('1300'))->toBeNull();
});

it('reads a file Excel saved as CSV UTF-8, or as plain CSV on Windows', function (string $encoding) {
    Contact::factory()->customer()->create(['company_id' => $this->company->id, 'display_name' => 'Café Montréal']);
    Contact::factory()->vendor()->create(['company_id' => $this->company->id, 'display_name' => 'Café Montréal']);

    $encode = fn (string $csv): string => $encoding === 'UTF-8' ? "\u{FEFF}".$csv : mb_convert_encoding($csv, $encoding, 'UTF-8');

    expect(($this->preview)(OpeningTrialBalanceCsvImporter::class, $encode("account_code,debit,credit\n1000,500.00,\n3000,,500.00\n"))->errors)->toBe([])
        ->and(($this->preview)(OpeningCustomerBalancesCsvImporter::class, $encode("customer_display_name,balance\nCafé Montréal,250.00\n"))->errors)->toBe([])
        ->and(($this->preview)(OpeningVendorBalancesCsvImporter::class, $encode("vendor_display_name,balance\nCafé Montréal,250.00\n"))->errors)->toBe([])
        ->and(($this->commit)(OutstandingChequesCsvImporter::class, $encode("bank_account_code,cheque_no,cheque_date,payee_name,amount\n1000,1,2026-05-14,Hydro-Québec,150.00\n"))->errors)->toBe([])
        ->and(($this->commit)(DepositsInTransitCsvImporter::class, $encode("bank_account_code,deposit_date,description,amount\n1000,2026-06-29,Dépôt,50.00\n"))->errors)->toBe([]);

    expect(Cheque::query()->value('payee_name'))->toBe('Hydro-Québec');
})->with(['UTF-8', 'Windows-1252']);

it('reads inventory quantities and costs as written', function (string $row, ?string $qty, ?string $value, ?string $error) {
    Item::factory()->tracked()->create(['company_id' => $this->company->id, 'name' => 'Bolt', 'sku' => 'BOLT-1']);

    $result = ($this->commit)(InventoryOpeningBalanceCompanyImporter::class, "sku,qty_on_hand,unit_cost\nBOLT-1,{$row}\n");

    expect($result->errors)->toBe($error === null ? [] : [['row' => 2, 'message' => $error]])
        ->and($result->previewRows[0]['qty'] ?? null)->toBe($qty)
        ->and($result->previewRows[0]['value'] ?? null)->toBe($value)
        ->and((float) Item::query()->value('qty_on_hand_cached'))->toBe((float) str_replace(',', '', (string) $qty));
})->with([
    'thousands' => ['"1,200",4.50', '1,200.0000', '5,400.00', null],
    'decimal commas' => ['"2,5","4,50"', '2.5000', '11.25', null],
    'thousands in a decimal-comma file' => ['1.200,"4,50"', '1,200.0000', '5,400.00', null],
    'a unit after the quantity' => ['12 boxes,4.50', null, null, "Could not read qty_on_hand '12 boxes' as a number."],
    'no quantity' => [',4.50', null, null, 'qty_on_hand must be greater than zero.'],
    'a cost that is not one' => ['12,n/a', null, null, "Could not read unit_cost 'n/a' as a number."],
    'a negative cost' => ['12,(4.50)', null, null, 'unit_cost cannot be negative.'],
]);

it('reports fixed-asset figures it cannot read instead of taking them for zero', function (string $row, string $message) {
    $result = ($this->commit)(FixedAssetsCompanyImporter::class, "asset_no,name,asset_account_code,accum_depreciation_account_code,acquired_date,cost,salvage_value,accumulated_depreciation_to_date,useful_life_months\nFA-1,Truck,1500,1510,2024-01-15,{$row}\n");

    expect($result->errors)->toBe([['row' => 2, 'message' => $message]])
        ->and(Asset::query()->count())->toBe(0);
})->with([
    'cost' => ['45k,,,', "Could not read cost '45k' as a number."],
    'salvage' => ['45000,n/a,,', "Could not read salvage_value 'n/a' as a number."],
    'negative salvage' => ['45000,(5000),,', 'salvage_value cannot be negative.'],
    'depreciation' => ['45000,,18000 approx,', "Could not read accumulated_depreciation_to_date '18000 approx' as a number."],
    'life in years' => ['45000,,,5 years', "Could not read useful_life_months '5 years' as a number."],
    'part of a month' => ['45000,,,60.5', 'useful_life_months must be a whole number of months.'],
]);

it('reads the dates of outstanding items the way the organization’s country writes them, and says so', function (Country $country, string $chequeDate, string $written) {
    ($this->useCompany)($country);

    $cheques = "bank_account_code,cheque_no,cheque_date,payee_name,amount\n1000,1001,05/03/2026,Hydro,150.00\n";
    $deposits = "bank_account_code,deposit_date,description,amount\n1000,05/03/2026,Takings,50.00\n";
    $bank = Account::query()->where('subtype', 'bank')->orderBy('code')->value('code');

    $preview = ($this->preview)(OutstandingChequesCsvImporter::class, str_replace("\n1000,", "\n{$bank},", $cheques));
    expect($preview->errors)->toBe([])
        ->and($preview->warnings)->toHaveCount(1)
        ->and($preview->warnings[0])->toContain('Dates such as 05/03/2026 can be read two ways')->toContain($written)
        ->and($preview->previewRows[0]['name'])->toBe("#1001 — Hydro — {$written}");

    $preview = ($this->preview)(DepositsInTransitCsvImporter::class, str_replace("\n1000,", "\n{$bank},", $deposits));
    expect($preview->warnings)->toHaveCount(1)
        ->and($preview->previewRows[0]['name'])->toBe("Takings — {$written}");

    $preview = ($this->preview)(FixedAssetsCompanyImporter::class, "asset_no,name,asset_account_code,acquired_date,cost\nFA-1,Truck,".Account::query()->where('subtype', 'fixed_asset')->orderBy('code')->value('code').",05/03/2026,100.00\n");
    expect($preview->warnings)->toHaveCount(1)
        ->and($preview->previewRows[0]['name'])->toBe("FA-1 — Truck — {$written}");

    ($this->commit)(OutstandingChequesCsvImporter::class, str_replace("\n1000,", "\n{$bank},", $cheques));
    ($this->commit)(DepositsInTransitCsvImporter::class, str_replace("\n1000,", "\n{$bank},", $deposits));

    expect(Cheque::query()->sole()->cheque_date->toDateString())->toBe($chequeDate)
        ->and(Deposit::query()->sole()->deposit_date->toDateString())->toBe($chequeDate);
})->with([
    'Canada' => [Country::Canada, '2026-05-03', 'May 3, 2026'],
    'United Kingdom' => [Country::UnitedKingdom, '2026-03-05', 'Mar 5, 2026'],
]);

it('lets another date in the file settle the order, without a warning', function () {
    $result = ($this->commit)(OutstandingChequesCsvImporter::class, "bank_account_code,cheque_no,cheque_date,payee_name,amount\n1000,1001,05/03/2026,Hydro,150.00\n1000,1002,25/03/2026,Bell,60.00\n");

    expect($result->errors)->toBe([])
        ->and($result->warnings)->toBe([])
        ->and(Cheque::query()->where('cheque_no', '1001')->sole()->cheque_date->toDateString())->toBe('2026-03-05');
});

it('refuses a date that does not exist', function (string $importer, string $csv, string $column) {
    expect(($this->preview)($importer, $csv)->errors)->toBe([['row' => 2, 'message' => "Could not read {$column} '2026-02-30' as a date. Write it as YYYY-MM-DD."]]);
})->with([
    'cheque' => [OutstandingChequesCsvImporter::class, "bank_account_code,cheque_no,cheque_date,payee_name,amount\n1000,1,2026-02-30,Hydro,150.00\n", 'cheque_date'],
    'deposit' => [DepositsInTransitCsvImporter::class, "bank_account_code,deposit_date,amount\n1000,2026-02-30,50.00\n", 'deposit_date'],
    'fixed asset' => [FixedAssetsCompanyImporter::class, "asset_no,name,asset_account_code,acquired_date,cost\nFA-1,Truck,1500,2026-02-30,100.00\n", 'acquired_date'],
]);

it('names the amount it could not read on a customer, vendor, cheque or deposit', function () {
    expect(($this->preview)(OpeningCustomerBalancesCsvImporter::class, "customer_display_name,balance\nAcme,12OO\n")->errors[0]['message'])->toBe("Could not read balance '12OO' as a number.")
        ->and(($this->preview)(OpeningVendorBalancesCsvImporter::class, "vendor_display_name,balance\nAcme,12OO\n")->errors[0]['message'])->toBe("Could not read balance '12OO' as a number.")
        ->and(($this->preview)(OutstandingChequesCsvImporter::class, "bank_account_code,cheque_no,cheque_date,payee_name,amount\n1000,1,2026-05-14,Hydro,12OO\n")->errors[0]['message'])->toBe("Could not read amount '12OO' as a number.")
        ->and(($this->preview)(DepositsInTransitCsvImporter::class, "bank_account_code,deposit_date,amount\n1000,2026-05-14,12OO\n")->errors[0]['message'])->toBe("Could not read amount '12OO' as a number.");
});
