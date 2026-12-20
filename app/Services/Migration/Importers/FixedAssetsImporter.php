<?php

namespace App\Services\Migration\Importers;

use App\Enums\AssetStatus;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\JournalEntry;
use App\Services\Accounting\OpeningBalanceAccountResolver;
use App\Services\Migration\Csv\CsvParser;
use App\Services\Migration\ImportContext;
use App\Services\Migration\ImportResult;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Imports fixed asset register entries. Each row creates one Asset record
 * and contributes to a single journal entry that:
 *
 *   DR   Asset Cost account                cost_cents
 *   CR   Accumulated Depreciation         accumulated_depreciation_to_date_cents
 *   CR   Opening Balance Equity           (cost - accum_dep) net
 *
 * Asset categories are upserted by name.
 */
class FixedAssetsImporter implements Importer
{
    public function __construct(
        protected CsvParser $parser,
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
    ) {}

    public function templateHeaders(): array
    {
        return [
            'asset_no', 'name', 'category_name',
            'asset_account_code', 'accum_depreciation_account_code', 'depreciation_expense_account_code',
            'acquired_date', 'in_service_date',
            'cost', 'salvage_value', 'useful_life_months',
            'accumulated_depreciation_to_date',
            'serial_number', 'location', 'description',
        ];
    }

    public function templateExampleRows(): array
    {
        return [[
            'asset_no' => 'FA-001',
            'name' => 'Delivery Truck',
            'category_name' => 'Vehicles',
            'asset_account_code' => '1500',
            'accum_depreciation_account_code' => '1510',
            'depreciation_expense_account_code' => '6900',
            'acquired_date' => '2024-01-15',
            'in_service_date' => '2024-01-15',
            'cost' => '45000.00',
            'salvage_value' => '5000.00',
            'useful_life_months' => '60',
            'accumulated_depreciation_to_date' => '18000.00',
            'serial_number' => 'VIN1234567890',
            'location' => 'Main yard',
            'description' => '2024 Ford F-150',
        ]];
    }

    public function preview(string $csvPath, ImportContext $ctx): ImportResult
    {
        return $this->run($csvPath, $ctx, true);
    }

    public function commit(string $csvPath, ImportContext $ctx): ImportResult
    {
        return $this->run($csvPath, $ctx, false);
    }

    protected function run(string $csvPath, ImportContext $ctx, bool $dryRun): ImportResult
    {
        $rows = $this->parser->parse($csvPath, ['asset_no', 'name', 'asset_account_code', 'acquired_date', 'cost'], $this->templateHeaders());
        $errors = [];
        $preview = [];
        $createdIds = [];

        $obe = app(OpeningBalanceAccountResolver::class)->resolve((int) $ctx->company->id);

        if (! $obe) {
            return new ImportResult(
                isDryRun: $dryRun,
                previewRows: [],
                errors: [['row' => 0, 'message' => __('Missing \'Opening Balance Equity\' account.')]],
            );
        }

        $accountByCode = Account::withoutGlobalScopes()
            ->where('company_id', $ctx->company->id)
            ->pluck('id', 'code');

        $accepted = [];
        $totalCostCents = 0;
        $totalAccumDepCents = 0;

        foreach ($rows as $i => $row) {
            $rowNum = $i + 2;
            $assetNo = $row['asset_no'];
            $name = $row['name'];

            if (! $assetNo || ! $name || ! $row['asset_account_code'] || ! $row['acquired_date']) {
                $errors[] = ['row' => $rowNum, 'message' => __('asset_no, name, asset_account_code and acquired_date are required.')];

                continue;
            }

            $acquiredDate = self::parseDate($row['acquired_date']);
            if ($acquiredDate === null) {
                $errors[] = ['row' => $rowNum, 'message' => self::dateError('acquired_date', $row['acquired_date'])];

                continue;
            }

            $inServiceDate = null;
            if ($row['in_service_date']) {
                $inServiceDate = self::parseDate($row['in_service_date']);
                if ($inServiceDate === null) {
                    $errors[] = ['row' => $rowNum, 'message' => self::dateError('in_service_date', $row['in_service_date'])];

                    continue;
                }

                if ($inServiceDate->lessThan($acquiredDate)) {
                    $errors[] = ['row' => $rowNum, 'message' => __('in_service_date cannot be before acquired_date.')];

                    continue;
                }
            }

            $costCents = CsvParser::parseCents($row['cost']) ?? 0;
            $salvageCents = CsvParser::parseCents($row['salvage_value']) ?? 0;
            $accumDepCents = CsvParser::parseCents($row['accumulated_depreciation_to_date']) ?? 0;

            if ($costCents <= 0) {
                $errors[] = ['row' => $rowNum, 'message' => __('cost must be greater than zero.')];

                continue;
            }

            if ($accumDepCents < 0 || $accumDepCents > max(0, $costCents - $salvageCents)) {
                $errors[] = ['row' => $rowNum, 'message' => __('accumulated_depreciation_to_date must be between zero and cost less salvage_value.')];

                continue;
            }

            $assetAccountId = $accountByCode[$row['asset_account_code']] ?? null;
            if (! $assetAccountId) {
                $errors[] = ['row' => $rowNum, 'message' => __('Asset account code \':code\' not found.', ['code' => $row['asset_account_code']])];

                continue;
            }

            $accumAccountId = $row['accum_depreciation_account_code']
                ? ($accountByCode[$row['accum_depreciation_account_code']] ?? null)
                : null;

            if ($accumDepCents > 0 && ! $accumAccountId) {
                $errors[] = ['row' => $rowNum, 'message' => __('accumulated_depreciation > 0 but accum_depreciation_account_code is missing or unknown.')];

                continue;
            }

            $depExpenseId = $row['depreciation_expense_account_code']
                ? ($accountByCode[$row['depreciation_expense_account_code']] ?? null)
                : null;

            $accepted[] = [
                'row' => $row,
                'acquired_date' => $acquiredDate,
                'in_service_date' => $inServiceDate,
                'cost' => $costCents,
                'salvage' => $salvageCents,
                'accum' => $accumDepCents,
                'asset_account_id' => (int) $assetAccountId,
                'accum_account_id' => $accumAccountId ? (int) $accumAccountId : null,
                'dep_expense_id' => $depExpenseId ? (int) $depExpenseId : null,
            ];

            $preview[] = [
                'row' => $rowNum,
                'asset_no' => $assetNo,
                'name' => $name,
                'cost' => CsvParser::centsLabel($costCents),
                'accumulated_depreciation' => CsvParser::centsLabel($accumDepCents),
                'net_book_value' => CsvParser::centsLabel($costCents - $accumDepCents),
            ];

            $totalCostCents += $costCents;
            $totalAccumDepCents += $accumDepCents;
        }

        if ($dryRun || $errors !== [] || $accepted === []) {
            return new ImportResult(
                isDryRun: $dryRun,
                previewRows: $preview,
                errors: $errors,
                createdIds: $createdIds,
                summary: [
                    'rows' => count($rows),
                    'accepted' => count($accepted),
                    'total_cost_cents' => $totalCostCents,
                    'total_accumulated_depreciation_cents' => $totalAccumDepCents,
                ],
            );
        }

        try {
            DB::transaction(function () use ($accepted, $ctx, $obe, &$createdIds): void {
                $entry = JournalEntry::withoutGlobalScopes()->create([
                    'company_id' => $ctx->company->id,
                    'entry_no' => $this->entryNumbers->next($ctx->company),
                    'entry_date' => $ctx->conversionDate->toDateString(),
                    'memo' => 'Opening fixed asset register — carried over from QuickBooks',
                ]);

                $order = 0;
                $netBookCents = 0;
                $accumByAccount = [];

                foreach ($accepted as $a) {
                    $row = $a['row'];
                    $costCents = $a['cost'];
                    $accumCents = $a['accum'];

                    $category = $this->resolveCategory($ctx->company->id, $row['category_name'], $a['asset_account_id'], $a['accum_account_id'], $a['dep_expense_id'], $row['useful_life_months']);

                    $asset = Asset::withoutGlobalScopes()->create([
                        'company_id' => $ctx->company->id,
                        'asset_no' => $row['asset_no'],
                        'name' => $row['name'],
                        'description' => $row['description'],
                        'asset_category_id' => $category?->id,
                        'asset_account_id' => $a['asset_account_id'],
                        'accumulated_depreciation_account_id' => $a['accum_account_id'],
                        'depreciation_expense_account_id' => $a['dep_expense_id'],
                        'serial_number' => $row['serial_number'],
                        'location' => $row['location'],
                        'acquired_date' => $a['acquired_date']->toDateString(),
                        'in_service_date' => $a['in_service_date']?->toDateString(),
                        'cost_cents' => $costCents,
                        'salvage_value_cents' => $a['salvage'],
                        // Already credited to accumulated depreciation below, so the
                        // schedule treats its earliest months as booked.
                        'prior_depreciation_cents' => $accumCents,
                        'useful_life_months' => $row['useful_life_months'] ? (int) $row['useful_life_months'] : null,
                        'status' => AssetStatus::InService,
                        'is_active' => true,
                    ]);
                    $createdIds[] = $asset->id;

                    $entry->lines()->create([
                        'account_id' => $a['asset_account_id'],
                        'debit_cents' => $costCents,
                        'credit_cents' => 0,
                        'memo' => "{$row['asset_no']} — {$row['name']} cost",
                        'line_order' => $order++,
                    ]);

                    if ($accumCents > 0 && $a['accum_account_id']) {
                        $key = $a['accum_account_id'];
                        $accumByAccount[$key] = ($accumByAccount[$key] ?? 0) + $accumCents;
                    }

                    $netBookCents += ($costCents - $accumCents);
                }

                foreach ($accumByAccount as $accountId => $cents) {
                    $entry->lines()->create([
                        'account_id' => (int) $accountId,
                        'debit_cents' => 0,
                        'credit_cents' => $cents,
                        'memo' => 'Accumulated depreciation — opening balance',
                        'line_order' => $order++,
                    ]);
                }

                if ($netBookCents !== 0) {
                    $entry->lines()->create([
                        'account_id' => $obe->id,
                        'debit_cents' => $netBookCents > 0 ? 0 : abs($netBookCents),
                        'credit_cents' => $netBookCents > 0 ? $netBookCents : 0,
                        'memo' => 'Opening balance equity — fixed assets',
                        'line_order' => $order++,
                    ]);
                }

                $entry->refresh();
                $this->journalPoster->post($entry);
            });
        } catch (Throwable $e) {
            $errors[] = ['row' => 0, 'message' => __('Import aborted: :error', ['error' => $e->getMessage()])];
        }

        return new ImportResult(
            isDryRun: $dryRun,
            previewRows: $preview,
            errors: $errors,
            createdIds: $createdIds,
            summary: [
                'rows' => count($rows),
                'accepted' => count($accepted),
                'total_cost_cents' => $totalCostCents,
                'total_accumulated_depreciation_cents' => $totalAccumDepCents,
            ],
        );
    }

    /**
     * Read a register date strictly, so preview catches what commit would
     * choke on or misread. Year first (2023-11-15, 2023/11/15, with or without
     * a time a spreadsheet tacked on) always works.
     * A slashed day-and-month date works only when it can be read one way:
     * 15/11/2023 and 11/15/2023 are both November 15, but 05/11/2023 could be
     * May 11 or 5 November and is refused rather than guessed.
     */
    protected static function parseDate(?string $value): ?CarbonImmutable
    {
        $value = trim((string) $value);

        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?$/', $value, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/', $value, $m)) {
            [$first, $second, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];

            if ($first > 12 && $second <= 12) {
                [$day, $month] = [$first, $second];
            } elseif ($second > 12 && $first <= 12) {
                [$month, $day] = [$first, $second];
            } else {
                return null;
            }
        } else {
            return null;
        }

        if ($year < 1900 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::create($year, $month, $day)->startOfDay();
    }

    protected static function dateError(string $column, ?string $value): string
    {
        return __('Use YYYY-MM-DD for :column (got \':value\').', ['column' => $column, 'value' => trim((string) $value)]);
    }

    protected function resolveCategory(int $companyId, ?string $name, int $assetAccountId, ?int $accumAccountId, ?int $depExpenseId, ?string $usefulLifeMonths): ?AssetCategory
    {
        if (! $name) {
            return null;
        }

        $existing = AssetCategory::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('name', $name)
            ->first();

        if ($existing) {
            return $existing;
        }

        return AssetCategory::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'name' => $name,
            'default_asset_account_id' => $assetAccountId,
            'default_accumulated_depreciation_account_id' => $accumAccountId,
            'default_depreciation_expense_account_id' => $depExpenseId,
            'default_useful_life_months' => $usefulLifeMonths ? (int) $usefulLifeMonths : null,
            'is_active' => true,
        ]);
    }
}
