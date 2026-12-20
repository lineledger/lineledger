<?php

namespace App\Services\OpeningBalances\Importers;

use App\Models\Company;
use App\Models\Contact;
use App\Models\OpeningBalanceState;
use App\Services\Migration\Csv\CsvParser;
use App\Services\Migration\Importers\CompanyCsvImporter;
use App\Services\Migration\Importers\HasOptionalCsvHeaders;
use App\Services\Migration\ImportResult;
use App\Services\OpeningBalances\VendorOpeningBalanceSync;
use App\Support\OpeningBalances\OpeningDocumentNumber;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The vendor mirror of {@see OpeningCustomerBalancesCsvImporter}: sets each
 * vendor's net opening AP balance (signed; negative = vendor credit) through
 * {@see VendorOpeningBalanceSync::set()}.
 */
class OpeningVendorBalancesCsvImporter implements CompanyCsvImporter, HasOptionalCsvHeaders
{
    public function __construct(
        protected CsvParser $parser,
        protected VendorOpeningBalanceSync $sync,
    ) {}

    public function templateHeaders(): array
    {
        return ['vendor_display_name', 'balance'];
    }

    /** @return list<string> */
    public function optionalHeaders(): array
    {
        return ['document_no'];
    }

    public function templateExampleRows(): array
    {
        return [
            ['vendor_display_name' => 'Office Supply Co.', 'document_no' => 'BILL-88213', 'balance' => '425.00'],
            ['vendor_display_name' => 'Fraser Fuel', 'document_no' => 'VC-2027-009', 'balance' => '-30.00'],
        ];
    }

    public function previewForCompany(string $csvPath, Company $company): ImportResult
    {
        return $this->run($csvPath, $company, true);
    }

    public function commitForCompany(string $csvPath, Company $company): ImportResult
    {
        return $this->run($csvPath, $company, false);
    }

    protected function run(string $csvPath, Company $company, bool $dryRun): ImportResult
    {
        $state = OpeningBalanceState::for($company);

        if (! $state) {
            return new ImportResult($dryRun, [], [['row' => 0, 'message' => __('Open the Opening Balances workspace first.')]]);
        }

        try {
            $rows = $this->parser->parse($csvPath, $this->templateHeaders(), $this->optionalHeaders());
        } catch (Throwable $e) {
            return new ImportResult($dryRun, [], [['row' => 0, 'message' => $e->getMessage()]]);
        }

        $errors = [];
        $preview = [];
        $accepted = [];

        $contacts = Contact::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_vendor', true)
            ->get()
            ->keyBy('display_name');

        $mark = CsvParser::decimalMark(CsvParser::cells($rows, ['balance']));

        foreach ($rows as $i => $row) {
            $rowNum = $i + 2;
            $name = $row['vendor_display_name'];
            $balance = CsvParser::parseCents($row['balance'], $mark);

            if (! $name || $balance === null) {
                $errors[] = ['row' => $rowNum, 'message' => CsvParser::unreadable($row, ['balance' => $balance]) ?? __('vendor_display_name and balance are required.')];

                continue;
            }

            $contact = $contacts->get($name);

            if (! $contact) {
                $errors[] = ['row' => $rowNum, 'message' => __('Vendor \':name\' not found. Create vendors before importing balances.', ['name' => $name])];

                continue;
            }

            if (isset($accepted[$contact->id])) {
                $errors[] = ['row' => $rowNum, 'message' => __('Vendor \':name\' appears more than once.', ['name' => $name])];

                continue;
            }

            $documentNo = OpeningDocumentNumber::normalize($row['document_no'] ?? null);

            if (OpeningDocumentNumber::isTooLong($documentNo)) {
                $errors[] = ['row' => $rowNum, 'message' => __('document_no is longer than :max characters.', ['max' => OpeningDocumentNumber::MAX_LENGTH])];

                continue;
            }

            $current = $this->sync->currentFor($contact)['net'];
            $accepted[$contact->id] = ['contact' => $contact, 'balance' => $balance, 'document_no' => $documentNo];

            $preview[] = [
                'row' => $rowNum,
                'name' => $name,
                'action' => $current === $balance ? 'unchanged' : ($current === 0 ? 'create' : 'update'),
                'balance' => CsvParser::centsLabel($balance),
            ];
        }

        $summary = [
            'rows' => count($rows),
            'created' => collect($preview)->where('action', 'create')->count(),
            'updated' => collect($preview)->where('action', 'update')->count(),
            'total_cents' => array_sum(array_map(fn ($a) => $a['balance'], $accepted)),
        ];

        if ($dryRun || $errors !== []) {
            return new ImportResult($dryRun, $preview, $errors, [], $summary);
        }

        try {
            DB::transaction(function () use ($state, $accepted): void {
                foreach ($accepted as $entry) {
                    $this->sync->set($state, $entry['contact'], $entry['balance'], $entry['document_no']);
                }
            });
        } catch (Throwable $e) {
            $errors[] = ['row' => 0, 'message' => __('Import aborted: :error', ['error' => $e->getMessage()])];
        }

        return new ImportResult($dryRun, $preview, $errors, [], $summary);
    }
}
