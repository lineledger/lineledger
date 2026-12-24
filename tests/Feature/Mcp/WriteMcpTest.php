<?php

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\InvoiceStatus;
use App\Enums\McpProposalStatus;
use App\Enums\Section;
use App\Mcp\Tools\Write\ConfirmProposalTool;
use App\Mcp\Tools\Write\ProposeExpenseTool;
use App\Mcp\Tools\Write\ProposeInvoiceTool;
use App\Mcp\Tools\Write\ProposeJournalEntryTool;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\McpWriteProposal;
use App\Models\TaxCode;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Mcp\Request;
use Laravel\Passport\Passport;

/*
 | Drives the write-enabled MCP tools directly (instantiate the Tool, call handle()
 | with a Request), mirroring the read-tool tests. The propose tools must write
 | NOTHING; only ConfirmProposal commits, exactly once, idempotently.
 */

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** Turn on the doubly-opt-in gate: operator config flag + per-company toggle. */
function enableAgenticWrites(Company $company): void
{
    config(['mcp.write_enabled' => true]);

    $settings = $company->settings ?? [];
    $settings['mcp'] = array_merge($settings['mcp'] ?? [], ['agentic_writes' => true]);
    $company->forceFill(['settings' => $settings])->save();
}

function firstAccount(AccountType $type): Account
{
    return Account::query()
        ->where('type', $type->value)
        ->selectableForItemAccount()
        ->orderBy('code')
        ->firstOrFail();
}

function mcpBankAccount(): Account
{
    return Account::query()
        ->where('subtype', AccountSubtype::Bank->value)
        ->orderBy('code')
        ->firstOrFail();
}

/** A bound, write-enabled tenant with a full-access API key. */
function writableTenant(): Company
{
    $company = Company::factory()->create();
    enableAgenticWrites($company);
    bindMcpTenant($company);

    return $company;
}

it('Propose: stages an invoice and writes nothing to the ledger', function () {
    $company = writableTenant();
    $customer = Contact::factory()->customer()->create();
    $income = firstAccount(AccountType::Income);

    $response = (new ProposeInvoiceTool)->handle(new Request([
        'contact_id' => $customer->id,
        'invoice_date' => '2026-03-01',
        'lines' => [
            ['account' => $income->id, 'description' => 'Consulting', 'quantity' => 2, 'unit_price' => 100],
        ],
    ]));

    expect($response->isError())->toBeFalse();
    expect(Invoice::count())->toBe(0);
    expect(JournalEntry::count())->toBe(0);
    expect(McpWriteProposal::count())->toBe(1);

    $proposal = McpWriteProposal::firstOrFail();
    expect($proposal->status)->toBe(McpProposalStatus::Pending);
    expect((string) $response->content())->toContain($proposal->idempotency_key);
    expect((string) $response->content())->toContain('200.00'); // 2 x $100 subtotal
});

it('Confirm: posts exactly once and a replay is a no-op', function () {
    $company = writableTenant();
    $customer = Contact::factory()->customer()->create();
    $income = firstAccount(AccountType::Income);

    $propose = (new ProposeInvoiceTool)->handle(new Request([
        'contact_id' => $customer->id,
        'invoice_date' => '2026-03-01',
        'lines' => [
            ['account' => $income->id, 'description' => 'Consulting', 'quantity' => 1, 'unit_price' => 500],
        ],
    ]));
    expect($propose->isError())->toBeFalse();

    $token = McpWriteProposal::firstOrFail()->idempotency_key;

    $confirm = (new ConfirmProposalTool)->handle(new Request(['token' => $token]));

    expect($confirm->isError())->toBeFalse();
    expect(Invoice::count())->toBe(1);
    expect(JournalEntry::count())->toBe(1);

    $proposal = McpWriteProposal::firstOrFail();
    expect($proposal->status)->toBe(McpProposalStatus::Confirmed);
    expect($proposal->confirmed_journal_entry_id)->not->toBeNull();

    // Replay: same token, nothing changes.
    $again = (new ConfirmProposalTool)->handle(new Request(['token' => $token]));

    expect($again->isError())->toBeFalse();
    expect((string) $again->content())->toContain('already confirmed');
    expect(Invoice::count())->toBe(1);
    expect(JournalEntry::count())->toBe(1);
});

it('Propose: asks for the price of a line, so nothing is given away by leaving it out', function (array $price) {
    $company = writableTenant();
    $customer = Contact::factory()->customer()->create();
    $income = firstAccount(AccountType::Income);

    $response = (new ProposeInvoiceTool)->handle(new Request([
        'contact_id' => $customer->id,
        'invoice_date' => '2026-03-01',
        'lines' => [['account' => $income->id, 'description' => 'Mug', 'quantity' => 3, ...$price]],
    ]));

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('a numeric "unit_price" is required')
        ->and(McpWriteProposal::count())->toBe(0);
})->with(['left out' => [[]], 'null' => [['unit_price' => null]]]);

it('Confirm: posts an invoice that comes to 0.00, paid at once', function () {
    $company = writableTenant();
    $customer = Contact::factory()->customer()->create();
    $income = firstAccount(AccountType::Income);

    (new ProposeInvoiceTool)->handle(new Request([
        'contact_id' => $customer->id,
        'invoice_date' => '2026-03-01',
        'lines' => [['account' => $income->id, 'description' => 'Free sample', 'quantity' => 1, 'unit_price' => 0]],
    ]));

    $confirm = (new ConfirmProposalTool)->handle(new Request(['token' => McpWriteProposal::firstOrFail()->idempotency_key]));

    expect($confirm->isError())->toBeFalse()
        ->and(Invoice::sole()->status)->toBe(InvoiceStatus::Paid)
        ->and(McpWriteProposal::firstOrFail()->confirmed_journal_entry_id)->not->toBeNull();
});

it('Propose: rejects a line targeting a system/control account', function () {
    $company = writableTenant();
    $income = firstAccount(AccountType::Income);
    $ar = Account::query()
        ->where('subtype', AccountSubtype::AccountsReceivable->value)
        ->firstOrFail();

    $response = (new ProposeJournalEntryTool)->handle(new Request([
        'entry_date' => '2026-03-01',
        'lines' => [
            ['account' => $ar->id, 'debit' => 100],
            ['account' => $income->id, 'credit' => 100],
        ],
    ]));

    expect($response->isError())->toBeTrue();
    expect((string) $response->content())->toContain('system/control');
    expect(McpWriteProposal::count())->toBe(0);
    expect(JournalEntry::count())->toBe(0);
});

it('Confirm: a locked period blocks the post with no partial write', function () {
    $company = writableTenant();
    $company->forceFill(['lock_date' => '2026-12-31'])->save();

    $expense = firstAccount(AccountType::Expense);
    $bank = mcpBankAccount();

    $propose = (new ProposeExpenseTool)->handle(new Request([
        'expense_account' => $expense->id,
        'paid_from' => $bank->id,
        'amount' => 75,
        'date' => '2026-06-01', // on/before the lock date
    ]));

    expect($propose->isError())->toBeFalse();
    expect((string) $propose->content())->toContain('lock'); // preview warns up front

    $token = McpWriteProposal::firstOrFail()->idempotency_key;
    $jeBefore = JournalEntry::count();

    $confirm = (new ConfirmProposalTool)->handle(new Request(['token' => $token]));

    expect($confirm->isError())->toBeTrue();
    expect((string) $confirm->content())->toContain('locked');
    // No partial write: the draft entry rolled back with the failed post.
    expect(JournalEntry::count())->toBe($jeBefore);

    $proposal = McpWriteProposal::firstOrFail();
    expect($proposal->status)->toBe(McpProposalStatus::Pending);
    expect($proposal->confirmed_journal_entry_id)->toBeNull();
});

it('Propose expense: refuses a paid_from the Expense form would refuse', function (string $case) {
    writableTenant();

    $paidFrom = match ($case) {
        'prepaid' => Account::query()->where('name', 'Prepaid Expenses')->firstOrFail(),
        'revenue' => firstAccount(AccountType::Income),
        'loan left switched off' => expensePaidFromAccount('2780', 'Shareholder Loan', AccountSubtype::CurrentLiability),
        'deactivated bank' => tap(mcpBankAccount())->update(['is_active' => false]),
    };

    $response = (new ProposeExpenseTool)->handle(new Request([
        'expense_account' => firstAccount(AccountType::Expense)->id,
        'paid_from' => $paidFrom->id,
        'amount' => 75,
        'date' => '2026-06-01',
    ]));

    expect($response->isError())->toBeTrue();
    expect((string) $response->content())->toContain('Use to pay expenses');
    expect(McpWriteProposal::count())->toBe(0);
})->with(['prepaid', 'revenue', 'loan left switched off', 'deactivated bank']);

it('Propose expense: commits against an account switched on with Use to pay expenses', function () {
    writableTenant();
    $loan = expensePaidFromAccount('2780', 'Shareholder Loan', AccountSubtype::CurrentLiability, forExpenses: true);

    $propose = (new ProposeExpenseTool)->handle(new Request([
        'expense_account' => firstAccount(AccountType::Expense)->id,
        'paid_from' => $loan->id,
        'amount' => 75,
        'date' => '2026-06-01',
    ]));

    expect($propose->isError())->toBeFalse();

    $confirm = (new ConfirmProposalTool)->handle(new Request(['token' => McpWriteProposal::firstOrFail()->idempotency_key]));

    expect($confirm->isError())->toBeFalse();
    expect($loan->fresh()->balance_cents)->toBe(7500);
});

it('Confirm expense: refuses when the account stopped qualifying after the proposal', function () {
    writableTenant();
    $loan = expensePaidFromAccount('2780', 'Shareholder Loan', AccountSubtype::CurrentLiability, forExpenses: true);

    (new ProposeExpenseTool)->handle(new Request([
        'expense_account' => firstAccount(AccountType::Expense)->id,
        'paid_from' => $loan->id,
        'amount' => 75,
        'date' => '2026-06-01',
    ]));

    $loan->update(['use_for_expenses' => false]);
    $jeBefore = JournalEntry::count();

    $confirm = (new ConfirmProposalTool)->handle(new Request(['token' => McpWriteProposal::firstOrFail()->idempotency_key]));

    expect($confirm->isError())->toBeTrue();
    expect((string) $confirm->content())->toContain('Use to pay expenses');
    expect(JournalEntry::count())->toBe($jeBefore);
    expect(McpWriteProposal::firstOrFail()->status)->toBe(McpProposalStatus::Pending);
});

it('Confirm: a token cannot commit another company\'s proposal', function () {
    // Company A stages a proposal.
    $companyA = writableTenant();
    $customer = Contact::factory()->customer()->create();
    $income = firstAccount(AccountType::Income);

    (new ProposeInvoiceTool)->handle(new Request([
        'contact_id' => $customer->id,
        'invoice_date' => '2026-03-01',
        'lines' => [['account' => $income->id, 'quantity' => 1, 'unit_price' => 100]],
    ]));

    $token = McpWriteProposal::withoutGlobalScopes()->firstOrFail()->idempotency_key;

    // Switch to company B and try to confirm A's token.
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    $companyB = writableTenant();

    $response = (new ConfirmProposalTool)->handle(new Request(['token' => $token]));

    expect($response->isError())->toBeTrue();
    expect((string) $response->content())->toContain('No proposal');

    // A's proposal is untouched and nothing was posted anywhere.
    $proposal = McpWriteProposal::withoutGlobalScopes()->firstOrFail();
    expect($proposal->status)->toBe(McpProposalStatus::Pending);
    expect(Invoice::withoutGlobalScopes()->count())->toBe(0);
    expect(JournalEntry::withoutGlobalScopes()->count())->toBe(0);
});

it('Propose: refused when agentic writes are not enabled for the company', function () {
    $company = Company::factory()->create();
    config(['mcp.write_enabled' => true]); // operator on, company OFF
    bindMcpTenant($company);

    $income = firstAccount(AccountType::Income);
    $customer = Contact::factory()->customer()->create();

    $response = (new ProposeInvoiceTool)->handle(new Request([
        'contact_id' => $customer->id,
        'invoice_date' => '2026-03-01',
        'lines' => [['account' => $income->id, 'quantity' => 1, 'unit_price' => 100]],
    ]));

    expect($response->isError())->toBeTrue();
    expect((string) $response->content())->toContain('not enabled agentic writes');
    expect(McpWriteProposal::count())->toBe(0);
});

it('Confirm: says why when an invoice\'s tax has no agency, writes nothing, and works once it has one', function () {
    writableTenant();
    $levy = TaxCode::create(['code' => 'LEVY', 'name' => 'Local levy', 'rate_basis_points' => 300, 'agency_id' => null]);

    (new ProposeInvoiceTool)->handle(new Request([
        'contact_id' => Contact::factory()->customer()->create()->id,
        'invoice_date' => '2026-03-01',
        'lines' => [['account' => firstAccount(AccountType::Income)->id, 'quantity' => 1, 'unit_price' => 100, 'tax_code_id' => $levy->id]],
    ]));
    $token = McpWriteProposal::firstOrFail()->idempotency_key;

    $refused = (new ConfirmProposalTool)->handle(new Request(['token' => $token]));

    expect($refused->isError())->toBeTrue()
        ->and((string) $refused->content())->toContain('nothing was written')->toContain('Tax code LEVY has no tax agency')
        ->and(Invoice::count())->toBe(0)
        ->and(McpWriteProposal::firstOrFail()->status)->toBe(McpProposalStatus::Pending);

    $levy->update(['agency_id' => TaxCode::query()->whereNotNull('agency_id')->value('agency_id')]);

    expect((new ConfirmProposalTool)->handle(new Request(['token' => $token]))->isError())->toBeFalse()
        ->and(Invoice::sole()->journal_entry_id)->not->toBeNull();
});

/** Stage an invoice as whoever is bound now, and return its token. */
function stagedInvoiceToken(): string
{
    $response = (new ProposeInvoiceTool)->handle(new Request([
        'contact_id' => Contact::factory()->customer()->create()->id,
        'invoice_date' => '2026-03-01',
        'lines' => [['account' => firstAccount(AccountType::Income)->id, 'quantity' => 1, 'unit_price' => 100]],
    ]));
    expect($response->isError())->toBeFalse();

    return McpWriteProposal::query()->latest('id')->firstOrFail()->idempotency_key;
}

it('Confirm: two confirmations at once post once, and both answer with the result', function () {
    writableTenant();
    $token = stagedInvoiceToken();

    // The other confirmation runs in full just as this one starts to write.
    $other = null;
    Event::listen(TransactionBeginning::class, function () use (&$other, $token): void {
        if ($other === null) {
            $other = false;
            $other = (new ConfirmProposalTool)->handle(new Request(['token' => $token]));
        }
    });

    $locking = [];
    DB::listen(function (QueryExecuted $query) use (&$locking): void {
        if (str_contains($query->sql, 'mcp_write_proposals') && str_contains($query->sql, 'for update')) {
            $locking[] = $query->sql;
        }
    });

    $second = (new ConfirmProposalTool)->handle(new Request(['token' => $token]));

    expect($other->isError())->toBeFalse()
        ->and($second->isError())->toBeFalse()
        ->and((string) $second->content())->toContain('already confirmed')
        ->toContain(JournalEntry::query()->sole()->entry_no)
        ->and(Invoice::query()->count())->toBe(1);

    if (DB::getDriverName() === 'mysql') {
        expect($locking)->toHaveCount(2);
    }
});

it('Confirm: an API key confirms only what it proposed, and learns nothing of another\'s proposal', function () {
    $company = writableTenant();
    $proposer = app('current_api_key');
    $token = stagedInvoiceToken();

    bindMcpTenant($company);
    $other = app('current_api_key');
    $confirm = fn (string $token) => (new ConfirmProposalTool)->handle(new Request(['token' => $token]));
    $unknown = (string) $confirm('no-such-token')->content();

    expect($confirm($token)->isError())->toBeTrue()
        ->and((string) $confirm($token)->content())->toBe($unknown)
        ->and(McpWriteProposal::query()->sole()->status)->toBe(McpProposalStatus::Pending)
        ->and(Invoice::query()->count())->toBe(0);

    app()->instance('current_api_key', $proposer);
    expect($confirm($token)->isError())->toBeFalse();

    // Already confirmed, it is still unknown to the other key.
    app()->instance('current_api_key', $other);
    expect((string) $confirm($token)->content())->toBe($unknown);
});

it('Confirm: a signed-in person confirms their own proposals only', function () {
    $company = writableTenant();
    $key = app('current_api_key');
    $keyToken = stagedInvoiceToken();
    app()->forgetInstance('current_api_key');

    $proposer = customSectionsMember($company, [Section::Customers]);
    $colleague = customSectionsMember($company, [Section::Customers]);
    $confirm = fn (string $token) => (new ConfirmProposalTool)->handle(new Request(['token' => $token]));

    Passport::actingAs($proposer, ['mcp:use']);
    $token = stagedInvoiceToken();
    expect((string) $confirm($keyToken)->content())->toContain('No proposal was found');

    Passport::actingAs($colleague, ['mcp:use']);
    expect((string) $confirm($token)->content())->toContain('No proposal was found');

    // An API key is another connection.
    app()->instance('current_api_key', $key);
    expect((string) $confirm($token)->content())->toContain('No proposal was found')
        ->and(Invoice::query()->count())->toBe(0);
    app()->forgetInstance('current_api_key');

    Passport::actingAs($proposer, ['mcp:use']);
    expect($confirm($token)->isError())->toBeFalse()
        ->and(Invoice::query()->count())->toBe(1);
});
