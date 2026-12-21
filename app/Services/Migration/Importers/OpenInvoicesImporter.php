<?php

namespace App\Services\Migration\Importers;

use App\Enums\Country;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Invoice;
use App\Services\Accounting\OpeningBalanceAccountResolver;
use App\Services\Migration\Csv\CsvDates;
use App\Services\Migration\Csv\CsvParser;
use App\Services\Migration\ImportContext;
use App\Services\Migration\ImportResult;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\InvoicePoster;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Imports open (unpaid / partially-paid) customer invoices at conversion date.
 *
 * Each row becomes an Invoice with is_opening_balance=true. The synthetic
 * single line targets Opening Balance Equity (subtype Equity, code 3000),
 * so the existing InvoicePoster naturally posts:
 *   DR Accounts Receivable          balance_remaining
 *   CR Opening Balance Equity       balance_remaining
 *
 * No revenue, tax, or COGS is recognised — those events happened in QB.
 */
class OpenInvoicesImporter implements Importer
{
    /** When importing a QuickBooks report the customer name is authoritative, so create it if missing. */
    protected bool $autoCreateMissingCustomers = false;

    public function __construct(
        protected CsvParser $parser,
        protected InvoicePoster $invoicePoster,
    ) {}

    public function templateHeaders(): array
    {
        return ['customer_display_name', 'invoice_no', 'invoice_date', 'due_date', 'balance_remaining', 'memo'];
    }

    public function templateExampleRows(): array
    {
        return [[
            'customer_display_name' => 'Acme Construction Ltd.',
            'invoice_no' => 'INV-1042',
            'invoice_date' => '2026-06-15',
            'due_date' => '2026-07-15',
            'balance_remaining' => '1250.00',
            'memo' => 'Carried over from QuickBooks',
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
        try {
            [$rows, $dates] = $this->normalizedRows($csvPath, $ctx->company->jurisdiction);
        } catch (Throwable $e) {
            return new ImportResult(isDryRun: $dryRun, previewRows: [], errors: [['row' => 0, 'message' => $e->getMessage()]]);
        }

        $errors = [];
        $preview = [];
        $createdIds = [];
        $created = 0;
        $totalCents = 0;
        $mark = CsvParser::decimalMark(CsvParser::cells($rows, ['balance_remaining']));

        $obe = $this->openingBalanceEquityAccount($ctx->company->id);

        if (! $obe) {
            return new ImportResult(
                isDryRun: $dryRun,
                previewRows: [],
                errors: [['row' => 0, 'message' => __('Missing \'Opening Balance Equity\' account — chart of accounts must include an Equity account named \'Opening Balance Equity\'.')]],
            );
        }

        $contactByName = Contact::withoutGlobalScopes()
            ->where('company_id', $ctx->company->id)
            ->where('is_customer', true)
            ->get(['id', 'display_name'])
            ->keyBy('display_name');

        $runner = function () use ($rows, $dates, $mark, $ctx, $obe, $contactByName, &$errors, &$preview, &$createdIds, &$created, &$totalCents, $dryRun): void {
            foreach ($rows as $i => $row) {
                $rowNum = $i + 2;
                $name = $row['customer_display_name'];
                $invoiceNo = $row['invoice_no'];
                $balanceCents = CsvParser::parseCents($row['balance_remaining'], $mark);

                if (! $name || ! $invoiceNo || $balanceCents === null) {
                    $errors[] = ['row' => $rowNum, 'message' => CsvParser::unreadable($row, ['balance_remaining' => $balanceCents]) ?? __('customer_display_name, invoice_no and balance_remaining are required.')];

                    continue;
                }

                if ($balanceCents <= 0) {
                    $errors[] = ['row' => $rowNum, 'message' => __('balance_remaining must be greater than zero.')];

                    continue;
                }

                $invoiceDate = $ctx->useOriginalDates && $row['invoice_date']
                    ? $dates->read($row['invoice_date'])
                    : $ctx->conversionDate;

                $dueDate = $row['due_date'] ? $dates->read($row['due_date']) : $invoiceDate;

                if ($invoiceDate === null || $dueDate === null) {
                    $column = $invoiceDate === null ? 'invoice_date' : 'due_date';
                    $errors[] = ['row' => $rowNum, 'message' => CsvDates::error($column, $row[$column])];

                    continue;
                }

                $contact = $contactByName->get($name);

                if (! $contact) {
                    // Native template: require the customer to exist (catches typos).
                    // QuickBooks report: the customer name is authoritative — create it.
                    if (! $this->autoCreateMissingCustomers) {
                        $errors[] = ['row' => $rowNum, 'message' => __('Customer \':name\' not found. Import customers before open invoices.', ['name' => $name])];

                        continue;
                    }

                    if (! $dryRun) {
                        $contact = Contact::withoutGlobalScopes()->create([
                            'company_id' => $ctx->company->id,
                            'display_name' => $name,
                            'is_customer' => true,
                            'is_active' => true,
                        ]);
                        $contactByName->put($name, $contact);
                    }
                }

                $preview[] = [
                    'row' => $rowNum,
                    'customer' => $name,
                    'invoice_no' => $invoiceNo,
                    'invoice_date' => CsvDates::label($invoiceDate),
                    'due_date' => CsvDates::label($dueDate),
                    'balance' => CsvParser::centsLabel($balanceCents),
                ];

                $totalCents += $balanceCents;

                if ($dryRun) {
                    continue;
                }

                $invoice = Invoice::withoutGlobalScopes()->create([
                    'company_id' => $ctx->company->id,
                    'contact_id' => $contact->id,
                    'invoice_no' => $invoiceNo,
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
                    'status' => InvoiceStatus::Draft,
                    'subtotal_cents' => $balanceCents,
                    'tax_cents' => 0,
                    'total_cents' => $balanceCents,
                    'amount_paid_cents' => 0,
                    'memo' => $row['memo'] ?? 'Opening balance — carried over from QuickBooks',
                    'is_opening_balance' => true,
                ]);

                $invoice->lines()->create([
                    'account_id' => $obe->id,
                    'description' => "Opening balance — QB invoice {$invoiceNo}",
                    'quantity' => '1.0000',
                    'unit_price_cents' => $balanceCents,
                    'line_subtotal_cents' => $balanceCents,
                    'line_tax_cents' => 0,
                    'line_total_cents' => $balanceCents,
                    'line_order' => 0,
                ]);

                $this->invoicePoster->post($invoice->fresh());

                $created++;
                $createdIds[] = $invoice->id;
            }
        };

        if ($dryRun) {
            $runner();
        } else {
            try {
                DB::transaction($runner);
            } catch (Throwable $e) {
                $errors[] = ['row' => 0, 'message' => __('Import aborted: :error', ['error' => $e->getMessage()])];
            }
        }

        return new ImportResult(
            isDryRun: $dryRun,
            previewRows: $preview,
            errors: $errors,
            createdIds: $createdIds,
            summary: [
                'created' => $created,
                'rows' => count($rows),
                'total_ar_cents' => $totalCents,
            ],
            warnings: $dates->warnings(),
        );
    }

    /**
     * Read the native template, or a QuickBooks "Open Invoices" report. The QB report
     * is grouped by customer and lists each open Invoice / Payment / Journal line with
     * an Open Balance; we net each customer's credits against their invoices (oldest
     * first) so a customer whose invoices and payments cancel out imports nothing.
     *
     * @return array{0: array<int, array<string, ?string>>, 1: CsvDates} The rows, keyed by {@see CsvParser::parse()}, and what reads their dates.
     */
    protected function normalizedRows(string $csvPath, Country $country): array
    {
        if ($this->isQuickBooksFormat($csvPath)) {
            $this->autoCreateMissingCustomers = true;

            return $this->parseQuickBooks($csvPath, $country);
        }

        $rows = $this->parser->parse($csvPath, ['customer_display_name', 'invoice_no', 'balance_remaining'], $this->templateHeaders());

        return [$rows, CsvDates::inRows($country, $rows, ['invoice_date', 'due_date'])];
    }

    protected function isQuickBooksFormat(string $csvPath): bool
    {
        $handle = CsvParser::open($csvPath);

        try {
            $n = 0;
            while (($row = fgetcsv($handle, escape: '')) !== false && $n++ < 15) {
                $map = $this->headerMap($row);

                if (isset($map['customer_display_name'])) {
                    return false;
                }
                if (isset($map['open balance'], $map['type'])) {
                    return true;
                }
            }

            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array{0: array<int, array<string, ?string>>, 1: CsvDates}
     */
    protected function parseQuickBooks(string $csvPath, Country $country): array
    {
        $handle = CsvParser::open($csvPath);

        try {
            $cols = null;
            $line = 0;
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                $line++;
                if ($row === [null] || $row === false) {
                    continue;
                }
                $map = $this->headerMap($row);
                if (isset($map['open balance'], $map['type'])) {
                    $cols = $map;
                    break;
                }
            }

            if ($cols === null) {
                throw new \RuntimeException(__('Could not find a header row. Use the template (customer_display_name, invoice_no, balance_remaining) or a QuickBooks "Open Invoices" report.'));
            }

            // Group rows under their customer section header (the leftmost column).
            $groups = [];
            $current = null;

            while (($cells = fgetcsv($handle, escape: '')) !== false) {
                $line++;
                if ($cells === [null] || $cells === false) {
                    continue;
                }

                $section = $this->valueAt($cells, 0);

                if ($section !== null) {
                    $current = str_starts_with(mb_strtolower($section), 'total') ? null : $section;

                    continue;
                }

                if ($current === null) {
                    continue;
                }

                $open = $this->col($cells, $cols, 'open balance');

                if ($open === null) {
                    continue;
                }

                $groups[$current][] = [
                    'line' => $line,
                    'num' => $this->col($cells, $cols, 'num'),
                    'date' => $this->col($cells, $cols, 'date'),
                    'due' => $this->col($cells, $cols, 'due date'),
                    'open' => $open,
                ];
            }

            $items = array_merge(...array_values($groups));
            $dates = new CsvDates($country, [...array_column($items, 'date'), ...array_column($items, 'due')]);

            return [$this->netOpenItems($groups, $dates, CsvParser::decimalMark(array_column($items, 'open'))), $dates];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Net each customer's credits (negative balances) against their open items
     * (positive balances), oldest first, and emit the remaining open invoices. A
     * balance that can't be read is emitted as it stands, to be reported on its row.
     *
     * @param  array<string, list<array{line: int, num: ?string, date: ?string, due: ?string, open: string}>>  $groups
     * @return array<int, array<string, ?string>>
     */
    protected function netOpenItems(array $groups, CsvDates $dates, string $mark): array
    {
        $rows = [];

        foreach ($groups as $customer => $lines) {
            $items = [];

            foreach ($lines as $item) {
                $open = CsvParser::parseCents($item['open'], $mark);

                if ($open === null) {
                    $rows[$item['line'] - 2] = $this->openInvoiceRow((string) $customer, $item['num'], $item, $item['open']);

                    continue;
                }

                $items[] = ['open' => $open] + $item;
            }

            $positives = array_values(array_filter($items, fn ($i) => $i['open'] > 0));
            $credit = array_sum(array_map(fn ($i) => -$i['open'], array_filter($items, fn ($i) => $i['open'] < 0)));

            usort($positives, fn ($a, $b) => $dates->read($a['date'])?->toDateString() <=> $dates->read($b['date'])?->toDateString());

            foreach ($positives as $idx => $item) {
                $applied = min($credit, $item['open']);
                $credit -= $applied;
                $remaining = $item['open'] - $applied;

                if ($remaining <= 0) {
                    continue;
                }

                $rows[$item['line'] - 2] = $this->openInvoiceRow(
                    (string) $customer,
                    ($item['num'] ?? '') !== '' ? $item['num'] : $this->openItemNumber((string) $customer, $idx + 1),
                    $item,
                    number_format($remaining / 100, 2, '.', ''),
                );
            }
        }

        return $rows;
    }

    /**
     * The number for an open item the report lists without one: OB-, the
     * customer and a count. A long name is cut to fit the column, with a short
     * hash of it so that two names starting alike don't get the same number.
     */
    protected function openItemNumber(string $customer, int $count): string
    {
        $number = 'OB-'.$customer.'-'.$count;

        if (mb_strlen($number) <= DocumentNumberGenerator::MAX_LENGTH) {
            return $number;
        }

        $end = '-'.substr(md5($customer), 0, 6).'-'.$count;

        return 'OB-'.mb_substr($customer, 0, DocumentNumberGenerator::MAX_LENGTH - strlen('OB-'.$end)).$end;
    }

    /**
     * @param  array{date: ?string, due: ?string, ...}  $item
     * @return array<string, ?string>
     */
    protected function openInvoiceRow(string $customer, ?string $invoiceNo, array $item, string $balance): array
    {
        return [
            'customer_display_name' => $customer,
            'invoice_no' => $invoiceNo,
            'invoice_date' => $item['date'],
            'due_date' => $item['due'],
            'balance_remaining' => $balance,
            'memo' => null,
        ];
    }

    /**
     * @param  array<int, ?string>  $row
     * @return array<string, int>
     */
    protected function headerMap(array $row): array
    {
        $map = [];
        foreach ($row as $i => $cell) {
            $header = strtolower(trim(CsvParser::toUtf8((string) ($cell ?? ''))));
            if ($header !== '' && ! isset($map[$header])) {
                $map[$header] = $i;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, ?string>  $cells
     * @param  array<string, int>  $cols
     */
    protected function col(array $cells, array $cols, string $key): ?string
    {
        return isset($cols[$key]) ? $this->valueAt($cells, $cols[$key]) : null;
    }

    /**
     * @param  array<int, ?string>  $cells
     */
    protected function valueAt(array $cells, int $index): ?string
    {
        return CsvParser::cell($cells[$index] ?? null);
    }

    protected function openingBalanceEquityAccount(int $companyId): ?Account
    {
        return app(OpeningBalanceAccountResolver::class)->resolve($companyId);
    }
}
