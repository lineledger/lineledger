<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Enums\Section;
use App\Mcp\Tools\InventoryStatusTool;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Access\Grant;
use Laravel\Mcp\Request;
use Livewire\Livewire;

/**
 * View balance decides who sees what a contact owes, what is in the bank and
 * what the stock is worth, on every page those activities open.
 */
beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    /** A member who holds View, and View balance or not, on each activity. */
    $this->viewer = function (bool $balances, Activity ...$activities): User {
        $actions = [PermissionAction::View, ...($balances ? [PermissionAction::ViewBalance] : [])];

        return grantedMember($this->company, collect($activities)
            ->mapWithKeys(fn (Activity $activity): array => [$activity->value => Grant::partial(...$actions)])
            ->all());
    };

    $this->url = fn (string $route, array $parameters = []): string => route($route, ['company' => $this->company->slug, ...$parameters]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

dataset('contact lists', [
    'customers' => ['customers', Activity::Customers, 'is_customer', 'ar_balance_cents'],
    'vendors' => ['vendors', Activity::Vendors, 'is_vendor', 'ap_balance_cents'],
]);

it('shows open balances on the list only with View balance', function (string $list, Activity $activity, string $flag, string $column) {
    Contact::factory()->create(['display_name' => 'Acme', $flag => true])->forceFill([$column => 123456])->save();

    $this->actingAs(($this->viewer)(true, $activity))->get(($this->url)("{$list}.index"))
        ->assertOk()->assertSee('Acme')->assertSee('Open balance')->assertSee('1,234.56');

    $this->actingAs(($this->viewer)(false, $activity))->get(($this->url)("{$list}.index"))
        ->assertOk()->assertSee('Acme')->assertDontSee('Open balance')->assertDontSee('1,234.56');
})->with('contact lists');

it('keeps the empty list as wide as its columns', function (string $list, Activity $activity, string $flag, string $column) {
    $this->actingAs(($this->viewer)(true, $activity))->get(($this->url)("{$list}.index"))->assertSee('colspan="5"', false);
    $this->actingAs(($this->viewer)(false, $activity))->get(($this->url)("{$list}.index"))->assertSee('colspan="4"', false);
})->with('contact lists');

it('does not sort the list by balance without View balance', function (string $list, Activity $activity, string $flag, string $column) {
    Contact::factory()->create(['display_name' => 'Aaa Small', $flag => true])->forceFill([$column => 100])->save();
    Contact::factory()->create(['display_name' => 'Bbb Large', $flag => true])->forceFill([$column => 900000])->save();
    Contact::factory()->create(['display_name' => 'Ccc Middle', $flag => true])->forceFill([$column => 5000])->save();

    $names = fn (User $user): array => Livewire::actingAs($user)
        ->withQueryParams(['sort' => 'open_balance', 'dir' => 'asc'])
        ->test("pages::{$list}.index", ['company' => $this->company])
        ->instance()->{$list}->pluck('display_name')->all();

    expect($names(($this->viewer)(true, $activity)))->toBe(['Aaa Small', 'Ccc Middle', 'Bbb Large'])
        ->and($names(($this->viewer)(false, $activity)))->toBe(['Aaa Small', 'Bbb Large', 'Ccc Middle']);

    Livewire::withQueryParams([])->actingAs(($this->viewer)(false, $activity))
        ->test("pages::{$list}.index", ['company' => $this->company])
        ->call('sortBy', 'open_balance')
        ->assertSet('sortField', 'name');
})->with('contact lists');

it('leaves the lists unchanged for the owner, the predefined roles with balances and unconverted members', function () {
    Contact::factory()->create(['display_name' => 'Acme', 'is_customer' => true, 'is_vendor' => true])
        ->forceFill(['ar_balance_cents' => 123456, 'ap_balance_cents' => 123456])->save();

    $members = [
        'customers.index' => [actAsCompanyOwner($this->company), predefinedRoleMember($this->company, PredefinedRole::FullAccess),
            predefinedRoleMember($this->company, PredefinedRole::Sales), customSectionsMember($this->company, [Section::Customers])],
        'vendors.index' => [actAsCompanyOwner($this->company), predefinedRoleMember($this->company, PredefinedRole::AccountsPayable),
            predefinedRoleMember($this->company, PredefinedRole::ViewOnly), customSectionsMember($this->company, [Section::Vendors])],
    ];

    foreach ($members as $route => $users) {
        foreach ($users as $user) {
            $this->actingAs($user)->get(($this->url)($route))->assertOk()->assertSee('1,234.56');
        }
    }

    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::Purchasing))
        ->get(($this->url)('vendors.index'))->assertOk()->assertDontSee('1,234.56');
});

it('opens a customer statement and its PDFs only with View balance', function () {
    $customer = Contact::factory()->customer()->create();
    $member = fn (PermissionAction ...$actions): User => grantedMember($this->company, [Activity::Customers->value => Grant::partial(PermissionAction::View, ...$actions)]);
    $page = ($this->url)('customers.statement', ['contact' => $customer->id]);

    $this->actingAs($member(PermissionAction::ViewBalance, PermissionAction::Print));
    $this->get($page)->assertOk();
    $this->get(($this->url)('customers.index'))->assertSee('customer-statement-button', false);
    $this->get(($this->url)('customers.statement.print', ['contact' => $customer->id]))->assertOk();

    $this->actingAs($member(PermissionAction::Print));
    $this->get($page)->assertForbidden();
    $this->get(($this->url)('customers.index'))->assertDontSee('customer-statement-button', false);
    $this->get(($this->url)('customers.statement.print', ['contact' => $customer->id]))->assertForbidden();
    $this->get(($this->url)('customers.statement.download', ['contact' => $customer->id]))->assertForbidden();
});

it('links the AR statement report to the customer statement only for someone who can open it', function () {
    $customer = Contact::factory()->customer()->create();
    $reports = [Activity::ReportsSales->value => Grant::full()];
    $url = ($this->url)('reports.contact-statement', ['contact' => $customer->id, 'kind' => 'ar']);

    $this->actingAs(grantedMember($this->company, [...$reports, Activity::Customers->value => Grant::partial(PermissionAction::View, PermissionAction::ViewBalance)]))
        ->get($url)->assertOk()->assertSee('statement-open-page', false);
    $this->actingAs(grantedMember($this->company, [...$reports, Activity::Customers->value => Grant::partial(PermissionAction::View)]))
        ->get($url)->assertOk()->assertDontSee('statement-open-page', false);
});

it('warns on an invoice over the credit limit without the amounts when the member may not see balances', function () {
    $over = Contact::factory()->customer()->create(['credit_limit_cents' => 100000]);
    $over->forceFill(['ar_balance_cents' => 123456])->save();
    $within = Contact::factory()->customer()->create(['credit_limit_cents' => 900000]);
    $within->forceFill(['ar_balance_cents' => 123456])->save();

    $form = fn (PermissionAction ...$actions) => Livewire::actingAs(grantedMember($this->company, [
        Activity::Invoices->value => Grant::full(),
        Activity::Customers->value => Grant::partial(PermissionAction::View, ...$actions),
    ]))->test('pages::invoices.form', ['company' => $this->company]);

    $form(PermissionAction::ViewBalance)
        ->set('contact_id', $over->id)->assertSeeHtml('invoice-credit-over')->assertSee('1,234.56')
        ->set('contact_id', $within->id)->assertSeeHtml('invoice-credit-status')->assertSee('1,234.56');

    $form()
        ->set('contact_id', $over->id)->assertSeeHtml('invoice-credit-over')->assertDontSee('1,234.56')->assertDontSeeHtml('invoice-credit-limit')
        ->set('contact_id', $within->id)->assertDontSeeHtml('invoice-credit-status');
});

it('shows the bank register without its balances to a member without View balance', function () {
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    postEntry($this->company, '2026-01-05', [['account' => $bank, 'debit' => 100000], ['account' => $income, 'credit' => 100000]]);
    postEntry($this->company, '2026-01-06', [['account' => $bank, 'debit' => 23456], ['account' => $income, 'credit' => 23456]]);
    app()->instance('current_company', $this->company);
    $url = ($this->url)('banking.register', ['account' => $bank->id]);

    $this->actingAs(($this->viewer)(true, Activity::Banking))->get($url)
        ->assertOk()->assertSee('234.56')->assertSee('1,234.56')->assertSee('Ledger balance')->assertSee('register-balance', false);

    $this->actingAs(($this->viewer)(false, Activity::Banking))->get($url)
        ->assertOk()->assertSee('234.56')->assertDontSee('1,234.56')
        ->assertDontSee('Ledger balance')->assertDontSee('Cleared balance')->assertDontSee('register-balance', false);
});

it('answers a request for a register balance only with View balance', function (string $method) {
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    postEntry($this->company, '2026-01-05', [['account' => $bank, 'debit' => 123456], ['account' => $income, 'credit' => 123456]]);
    $bank->journalLines()->update(['cleared_at' => '2026-01-06']);
    app()->instance('current_company', $this->company);

    $register = fn (bool $balances) => Livewire::actingAs(($this->viewer)($balances, Activity::Banking))
        ->test('pages::banking.register', ['company' => $this->company])
        ->set('account_id', $bank->id)
        ->call($method);

    $register(true)->assertOk()->assertReturned(123456);
    $register(false)->assertForbidden();
})->with(['clearedBalanceCents', 'ledgerBalanceCents', 'homeLedgerBalanceCents']);

it('shows stock quantities without costs or value to a member without View balance', function () {
    $item = Item::factory()->tracked()->create(['name' => 'Mug', 'qty_on_hand_cached' => 7, 'unit_cost_cents_cached' => 4321]);
    StockMovement::query()->create([
        'item_id' => $item->id, 'movement_date' => '2026-01-05', 'qty_change' => 7, 'unit_cost_cents' => 4321, 'total_cost_cents' => 30247,
    ]);
    $index = ($this->url)('inventory.index');
    $history = ($this->url)('inventory.item-history', ['item' => $item->id]);

    $this->actingAs(($this->viewer)(true, Activity::Inventory));
    $this->get($index)->assertOk()->assertSee('Total value')->assertSee('43.21')->assertSee('302.47');
    $this->get($history)->assertOk()->assertSee('43.21')->assertSee('302.47');

    foreach ([($this->viewer)(false, Activity::Inventory), predefinedRoleMember($this->company, PredefinedRole::Purchasing)] as $member) {
        $this->actingAs($member);
        $this->get($index)->assertOk()->assertSee('Mug')->assertDontSee('Total value')->assertDontSee('43.21')->assertDontSee('302.47');
        $this->get($history)->assertOk()->assertSee('Mug')->assertDontSee('43.21')->assertDontSee('302.47');
    }
});

it('leaves unit costs out of the assistant’s inventory answer without View balance', function () {
    Item::factory()->tracked()->create(['name' => 'Mug', 'qty_on_hand_cached' => 7, 'unit_cost_cents_cached' => 4321]);

    $answer = function (User $creator): string {
        bindMcpTenant($this->company);
        app('current_api_key')->forceFill(['created_by_user_id' => $creator->id]);

        return (string) (new InventoryStatusTool)->handle(new Request([]))->content();
    };

    expect($answer(($this->viewer)(true, Activity::Inventory)))->toContain('7 on hand')->toContain('43.21')
        ->and($answer(($this->viewer)(false, Activity::Inventory)))->toContain('7 on hand')->not->toContain('43.21');
});
