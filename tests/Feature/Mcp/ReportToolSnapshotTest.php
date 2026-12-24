<?php

declare(strict_types=1);

use App\Mcp\Tools\AccountsPayableTool;
use App\Mcp\Tools\AccountsReceivableTool;
use App\Mcp\Tools\BalanceSheetTool;
use App\Mcp\Tools\CashFlowTool;
use App\Mcp\Tools\InvoiceLinesTool;
use App\Mcp\Tools\ProfitAndLossTool;
use App\Mcp\Tools\SalesTaxTool;
use App\Mcp\Tools\TrialBalanceTool;
use App\Models\Company;
use App\Models\Invoice;
use Database\Seeders\DemoCompanySeeder;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;

/*
 * The MCP report tools' exact text, pinned on the demo organization at a fixed
 * date. The REST report endpoints share these tools' calculations
 * (app/Services/Reporting/Reports), and moving them must not change a single
 * character of what an assistant reads. A missing snapshot is written and the
 * test marked incomplete; delete a file under __snapshots__/ to re-record it
 * on purpose.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-13 12:00:00');
    $this->seed(DemoCompanySeeder::class);
    app()->forgetInstance('current_company');

    bindMcpTenant(Company::query()->where('slug', 'demo')->firstOrFail());
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('keeps each report tool\'s output byte for byte', function (string $name, string $tool, array $arguments) {
    /** @var Tool $instance */
    $instance = new $tool;
    $response = $instance->handle(new Request($arguments));

    expect($response->isError())->toBeFalse();

    $actual = withoutDatabaseIds((string) $response->content());
    $path = __DIR__."/__snapshots__/{$name}.txt";

    if (! is_file($path)) {
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, $actual);
        $this->markTestIncomplete("Recorded {$name}.txt");
    }

    expect($actual)->toBe((string) file_get_contents($path));
})->with([
    'trial-balance' => ['trial-balance', TrialBalanceTool::class, ['as_of' => '2026-12-13']],
    'trial-balance-mid-year' => ['trial-balance-mid-year', TrialBalanceTool::class, ['as_of' => '2026-06-30']],
    'profit-and-loss' => ['profit-and-loss', ProfitAndLossTool::class, ['start' => '2026-01-01', 'end' => '2026-12-31']],
    'profit-and-loss-quarter' => ['profit-and-loss-quarter', ProfitAndLossTool::class, ['start' => '2026-10-01', 'end' => '2026-12-31']],
    'balance-sheet' => ['balance-sheet', BalanceSheetTool::class, ['as_of' => '2026-12-13']],
    'cash-flow' => ['cash-flow', CashFlowTool::class, ['start' => '2026-01-01', 'end' => '2026-12-31']],
    'accounts-receivable' => ['accounts-receivable', AccountsReceivableTool::class, []],
    'accounts-payable' => ['accounts-payable', AccountsPayableTool::class, []],
    'sales-tax' => ['sales-tax', SalesTaxTool::class, ['start' => '2026-01-01', 'end' => '2026-12-31']],
    'invoice-lines' => ['invoice-lines', InvoiceLinesTool::class, ['start' => '2026-01-01', 'end' => '2026-12-31']],
    'invoice-lines-customer' => ['invoice-lines-customer', InvoiceLinesTool::class, ['customer' => 'Northwind', 'limit' => 5]],
]);

/**
 * Database ids differ from run to run (MySQL keeps auto-increment counters
 * across rolled-back tests). Check each "INV-… (API id N)" against the
 * invoice's real id, then store a placeholder instead of the number.
 */
function withoutDatabaseIds(string $text): string
{
    return (string) preg_replace_callback('/(\S+) \(API id (\d+)\)/', function (array $match): string {
        $id = Invoice::query()->where('invoice_no', $match[1])->value('id');
        expect((int) $match[2])->toBe((int) $id, "{$match[1]} reports the wrong API id");

        return "{$match[1]} (API id ·)";
    }, $text);
}
