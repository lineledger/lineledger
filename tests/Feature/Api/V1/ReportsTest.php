<?php

use App\Enums\ApiResource;
use App\Enums\PredefinedRole;
use App\Mcp\Tools\ProfitAndLossTool;
use App\Mcp\Tools\TrialBalanceTool;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Services\Reporting\OpenDocumentAgingBuilder;
use App\Services\Reporting\Reports\BalanceSheetReport;
use App\Services\Reporting\Reports\SalesTaxReport;
use App\Support\Access\PayrollDetail;
use App\Support\Api\ProblemType;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoCompanySeeder;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;

beforeEach(function () {
    Carbon::setTestNow('2026-12-13 12:00:00');
    $this->seed(DemoCompanySeeder::class);
    app()->forgetInstance('current_company');

    $this->company = Company::query()->where('slug', 'demo')->firstOrFail();
    $this->owner = User::query()->where('email', 'test@example.com')->firstOrFail();
    $this->h = reportKeyHeaders($this->company, $this->owner);
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * @param  list<string>  $abilities
 * @return array<string, string>
 */
function reportKeyHeaders(Company $company, User $creator, array $abilities = []): array
{
    ['plaintext' => $plain] = CompanyApiKey::mint($company, 'Reports', $creator->id, $abilities);

    return ['Authorization' => "Bearer {$plain}"];
}

/**
 * What the MCP tool prints for this company, with the API key bound as MCP binds it.
 */
function reportToolText(Company $company, string $tool, array $arguments): string
{
    bindMcpTenant($company);
    $text = (string) (new $tool)->handle(new Request($arguments))->content();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    return $text;
}

function reportMoney(Company $company, int $cents): string
{
    return Money::fromCents($cents, $company->currency_code)->format();
}

it('serves every report in the documented envelope', function (string $uri) {
    $response = $this->getJson("/api/v1/reports/{$uri}", $this->h)->assertOk();

    expect($response->json('meta.company.name'))->toBe('Demo Company Inc.')
        ->and($response->json('meta.currency'))->toBe('CAD')
        ->and($response->json('meta.generated_at'))->toEndWith('+00:00');
})->with([
    'trial-balance?as_of=2026-12-13',
    'profit-and-loss?start=2026-01-01&end=2026-12-31',
    'balance-sheet?as_of=2026-12-13',
    'cash-flow?start=2026-01-01&end=2026-12-31',
    'ar-aging?as_of=2026-12-13',
    'ap-aging?as_of=2026-12-13',
    'sales-tax?start=2026-01-01&end=2026-12-31',
]);

it('balances the trial balance and agrees with the MCP tool', function () {
    $data = $this->getJson('/api/v1/reports/trial-balance?as_of=2026-12-13', $this->h)->assertOk()->json('data');

    $debits = array_sum(array_column($data['rows'], 'debit_cents'));
    $credits = array_sum(array_column($data['rows'], 'credit_cents'));

    expect($data['rows'])->not->toBeEmpty()
        ->and($debits)->toBe($data['total_debit_cents'])
        ->and($credits)->toBe($data['total_credit_cents'])
        ->and($data['total_debit_cents'])->toBe($data['total_credit_cents']);

    $text = reportToolText($this->company, TrialBalanceTool::class, ['as_of' => '2026-12-13']);

    expect($text)->toContain('Total debits: '.reportMoney($this->company, $data['total_debit_cents']))
        ->and($text)->toContain('1000 Chequing');
});

it('reports the same profit and loss as the MCP tool', function () {
    $data = $this->getJson('/api/v1/reports/profit-and-loss?start=2026-01-01&end=2026-12-31', $this->h)->assertOk()->json('data');
    $text = reportToolText($this->company, ProfitAndLossTool::class, ['start' => '2026-01-01', 'end' => '2026-12-31']);

    expect($data['net_income_cents'])->toBe($data['total_income_cents'] - $data['total_expense_cents'])
        ->and($text)->toContain('Total income: '.reportMoney($this->company, $data['total_income_cents']))
        ->and($text)->toContain('Total expenses: '.reportMoney($this->company, $data['total_expense_cents']));
});

it('balances the balance sheet and matches the shared service', function () {
    $data = $this->getJson('/api/v1/reports/balance-sheet?as_of=2026-12-13', $this->h)->assertOk()->json('data');

    app()->instance('current_company', $this->company);
    $service = app(BalanceSheetReport::class)->build($this->company, CarbonImmutable::parse('2026-12-13'));

    expect($data)->toBe($service)
        ->and($data['assets_cents'])->toBe($data['liabilities_and_equity_cents']);
});

it('ages receivables and payables like the web reports', function (string $kind) {
    $data = $this->getJson("/api/v1/reports/{$kind}-aging?as_of=2026-12-13", $this->h)->assertOk()->json('data');

    app()->instance('current_company', $this->company);
    $web = app(OpenDocumentAgingBuilder::class)->summary($this->company, $kind, CarbonImmutable::parse('2026-12-13'), false);

    expect($data['totals']['total_cents'])->toBe($web['totals']['total'])
        ->and(count($data['rows']))->toBe(count($web['rows']))
        ->and(array_sum(array_column($data['rows'], 'total_cents')))->toBe($data['totals']['total_cents']);
})->with(['ar', 'ap']);

it('reports sales tax per agency from the shared service', function () {
    $data = $this->getJson('/api/v1/reports/sales-tax?start=2026-01-01&end=2026-12-31', $this->h)->assertOk()->json('data');

    app()->instance('current_company', $this->company);
    $service = app(SalesTaxReport::class)->build($this->company, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));

    expect($data['total_net_cents'])->toBe($service['total_net_cents'])
        ->and($data['total_net_cents'])->toBe($data['total_collected_cents'] - $data['total_paid_cents'])
        ->and(array_column($data['agencies'], 'net_cents'))->toBe(array_column($service['agencies'], 'net_cents'));
});

it('defaults a period to the fiscal year to date and rejects a malformed date', function () {
    $meta = $this->getJson('/api/v1/reports/profit-and-loss', $this->h)->assertOk()->json('meta');

    expect($meta['end'])->toBe('2026-12-13')
        ->and($meta['start'])->toBe('2026-01-01');

    assertApiProblem(
        $this->getJson('/api/v1/reports/trial-balance?as_of=13/12/2026', $this->h),
        ProblemType::ValidationFailed,
        422,
        'The as of field must match the format Y-m-d.',
        ['errors' => ['as_of' => ['The as of field must match the format Y-m-d.']]],
    );

    $this->getJson('/api/v1/reports/cash-flow?start=2026-06-01&end=2026-01-01', $this->h)->assertUnprocessable();
});

// ---- general ledger ---------------------------------------------------------

it('pages one account\'s ledger with a running balance that continues across pages', function () {
    $chequing = Account::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', '1000')->firstOrFail();
    $query = "account_id={$chequing->id}&start=2026-01-01&end=2026-12-31&per_page=2";

    $first = $this->getJson("/api/v1/reports/general-ledger?{$query}", $this->h)->assertOk();
    $second = $this->getJson("/api/v1/reports/general-ledger?{$query}&page=2", $this->h)->assertOk();
    $all = $this->getJson("/api/v1/reports/general-ledger?account_id={$chequing->id}&start=2026-01-01&end=2026-12-31&per_page=500", $this->h)->assertOk();

    $lastOfFirst = $first->json('data.lines.1.balance_cents');

    expect($first->json('meta.total'))->toBeGreaterThan(2)
        ->and($first->json('meta.next_page_url'))->toContain('page=2')
        ->and($second->json('data.page_opening_balance_cents'))->toBe($lastOfFirst)
        ->and($all->json('data.lines'))->toHaveCount($all->json('meta.total'))
        ->and(last($all->json('data.lines'))['balance_cents'])->toBe($all->json('data.closing_balance_cents'));
});

it('withholds payroll memos from a key whose creator cannot open pay runs', function () {
    $wages = Account::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', '6200')->firstOrFail();
    $uri = "/api/v1/reports/general-ledger?account_id={$wages->id}&start=2026-01-01&end=2026-12-31";

    $ownerMemos = array_column($this->getJson($uri, $this->h)->assertOk()->json('data.lines'), 'memo');
    $bookkeeper = reportKeyHeaders($this->company, predefinedRoleMember($this->company, PredefinedRole::Bookkeeper));
    $bookkeeperMemos = array_column($this->getJson($uri, $bookkeeper)->assertOk()->json('data.lines'), 'memo');

    expect($ownerMemos)->not->toBeEmpty()
        ->and($ownerMemos)->not->toContain(PayrollDetail::label())
        ->and(array_unique($bookkeeperMemos))->toBe([PayrollDetail::label()]);
});

it('refuses a ledger for a missing account or one in another organization', function () {
    $other = Company::factory()->create();
    $foreign = Account::query()->withoutGlobalScopes()->where('company_id', $other->id)->value('id');

    $this->getJson('/api/v1/reports/general-ledger', $this->h)->assertUnprocessable()->assertJsonValidationErrors('account_id');
    $this->getJson("/api/v1/reports/general-ledger?account_id={$foreign}", $this->h)->assertUnprocessable()->assertJsonValidationErrors('account_id');
});

// ---- scopes and permissions -------------------------------------------------

it('takes reports:read or the matching tool\'s scope', function (array $abilities, string $uri, bool $allowed) {
    $uri = str_replace('{account}', (string) Account::withoutGlobalScopes()->where('company_id', $this->company->id)->value('id'), $uri);

    $response = $this->getJson("/api/v1/reports/{$uri}", reportKeyHeaders($this->company, $this->owner, $abilities));

    $allowed ? $response->assertOk() : $response->assertForbidden()->assertJsonPath('type', fn (string $type) => str_ends_with($type, '/insufficient-scope'));
})->with([
    'reports:read → trial balance' => [['reports:read'], 'trial-balance', true],
    'reports:read → AP aging' => [['reports:read'], 'ap-aging', true],
    'accounting:read → trial balance' => [['accounting:read'], 'trial-balance', true],
    'accounting:read → general ledger' => [['accounting:read'], 'general-ledger?account_id={account}', true],
    'accounting:read → sales tax' => [['accounting:read'], 'sales-tax', false],
    'accounting:read → AR aging' => [['accounting:read'], 'ar-aging', false],
    'accounting:write → AP aging' => [['accounting:write'], 'ap-aging', false],
    'reports:read → sales tax' => [['reports:read'], 'sales-tax', true],
    'sales:read → AR aging' => [['sales:read'], 'ar-aging', true],
    'sales:read → trial balance' => [['sales:read'], 'trial-balance', false],
    'sales:read → AP aging' => [['sales:read'], 'ap-aging', false],
    'purchases:read → AP aging' => [['purchases:read'], 'ap-aging', true],
    'tax:read → sales tax' => [['tax:read'], 'sales-tax', true],
    'tax:read → balance sheet' => [['tax:read'], 'balance-sheet', false],
    'invoices:read → AR aging' => [['invoices:read'], 'ar-aging', false],
]);

it('caps a report at what the key\'s creator may see', function () {
    $receivables = reportKeyHeaders($this->company, predefinedRoleMember($this->company, PredefinedRole::AccountsReceivable));

    $this->getJson('/api/v1/reports/ar-aging', $receivables)->assertOk();
    $this->getJson('/api/v1/reports/trial-balance', $receivables)->assertForbidden()
        ->assertJsonPath('type', fn (string $type) => str_ends_with($type, '/insufficient-permission'));
    $this->getJson('/api/v1/reports/general-ledger?account_id=1', $receivables)->assertForbidden();
});

it('offers reports as a read-only scope no domain covers', function () {
    expect(ApiResource::Reports->isReadOnly())->toBeTrue()
        ->and(ApiResource::Reports->domain())->toBeNull()
        ->and(ApiResource::scopeValues())->toContain('reports:read')
        ->and(ApiResource::scopeValues())->not->toContain('reports:write');
});

// ---- invoice lines ------------------------------------------------------------

it('searches invoice lines like the MCP tool, with totals of every match', function () {
    $all = $this->getJson('/api/v1/invoice-lines?start=2026-01-01&end=2026-12-31', $this->h)->assertOk();
    $page = $this->getJson('/api/v1/invoice-lines?per_page=1', $this->h)->assertOk();
    $northwind = $this->getJson('/api/v1/invoice-lines?customer=northwind', $this->h)->assertOk();

    expect($all->json('data'))->toHaveCount($all->json('meta.total'))
        ->and($all->json('meta.totals.0.line_count'))->toBe($all->json('meta.total'))
        ->and($page->json('data'))->toHaveCount(1)
        ->and($page->json('meta.totals'))->toBe($all->json('meta.totals'))
        ->and($page->json('meta.last_page'))->toBe($all->json('meta.total'))
        ->and(array_values(array_unique(array_map(fn (array $line) => $line['invoice']['contact']['display_name'], $northwind->json('data')))))->toBe(['Northwind Traders']);

    $this->getJson('/api/v1/invoice-lines?status=bogus', $this->h)->assertUnprocessable()->assertJsonValidationErrors('status');
});

it('needs invoices:read and View on invoices for invoice lines', function () {
    $this->getJson('/api/v1/invoice-lines', reportKeyHeaders($this->company, $this->owner, ['invoices:read']))->assertOk();
    $this->getJson('/api/v1/invoice-lines', reportKeyHeaders($this->company, $this->owner, ['reports:read']))->assertForbidden();
    $this->getJson('/api/v1/invoice-lines', reportKeyHeaders($this->company, predefinedRoleMember($this->company, PredefinedRole::AccountsPayable)))->assertForbidden();
});
