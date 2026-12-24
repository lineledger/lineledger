<?php

use App\Enums\Section;
use App\Mcp\Resources\ContactsResource;
use App\Mcp\Tools\AccountBalanceTool;
use App\Mcp\Tools\ContactsDirectoryTool;
use App\Mcp\Tools\CustomerPaymentsTool;
use App\Mcp\Tools\FindContactTool;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use Laravel\Mcp\Request;

/*
 * Which contacts the MCP tools name: customers to who may view Customers,
 * vendors to who may view Vendors, employees to who may view Employees.
 */

beforeEach(function () {
    $this->company = Company::factory()->create()->refresh();
    app()->instance('current_company', $this->company);

    Contact::factory()->customer()->create(['display_name' => 'Maple Customer', 'email' => 'maple@example.test']);
    Contact::factory()->vendor()->create(['display_name' => 'Maple Vendor']);
    Contact::factory()->create(['display_name' => 'Maple Both', 'is_customer' => true, 'is_vendor' => true]);
    $this->employee = Contact::factory()->create(['display_name' => 'Maple Worker', 'is_customer' => false, 'is_vendor' => false, 'is_employee' => true]);

    // Connect with a key made by a member with these sections.
    $this->connectWith = function (Section ...$sections): void {
        $member = customSectionsMember($this->company, array_values($sections));
        app()->instance('current_api_key', CompanyApiKey::mint($this->company, 'Assistant', $member->id)['key']);
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('lists the kinds of contact the connection may view', function (string $class, array $sections, array $shown, array $hidden) {
    ($this->connectWith)(...$sections);

    $text = (string) (new $class)->handle(new Request([]))->content();

    foreach ($shown as $expected) {
        expect($text)->toContain($expected);
    }
    foreach ($hidden as $unexpected) {
        expect($text)->not->toContain($unexpected);
    }
})->with(['tool' => ContactsDirectoryTool::class, 'resource' => ContactsResource::class])->with([
    'vendors only' => [[Section::Vendors], ['Vendors for', 'Maple Vendor — Vendor', 'Maple Both — Vendor'], ['Maple Customer', 'maple@example.test', 'Customer &', 'Maple Worker']],
    'customers only' => [[Section::Customers], ['Customers for', 'Maple Customer — Customer', 'Maple Both — Customer'], ['Maple Vendor', '& Vendor', 'Maple Worker']],
    'both' => [[Section::Customers, Section::Vendors], ['Customers & vendors for', 'Maple Customer', 'Maple Vendor', 'Maple Both — Customer & Vendor'], ['Maple Worker']],
]);

it('finds one contact only among the kinds the connection may view', function () {
    ($this->connectWith)(Section::Vendors);
    $find = fn (string $name): string => (string) (new FindContactTool)->handle(new Request(['name' => $name]))->content();

    expect($find('Maple Customer'))->toContain('No customer or vendor matched')
        ->and($find('Maple'))->toContain('Maple Vendor')->not->toContain('Maple Customer')->not->toContain('Customer & Vendor')
        ->and($find('Maple Both'))->toContain('Maple Both (Vendor)');

    ($this->connectWith)(Section::Customers);
    expect($find('Maple Customer'))->toContain('maple@example.test');
});

it('finds an employee in an account\'s activity only for who may view Employees', function () {
    $look = fn (string $contact): string => (string) (new AccountBalanceTool)->handle(new Request([
        'account' => Account::query()->orderBy('code')->firstOrFail()->code,
        'contact' => $contact,
    ]))->content();

    ($this->connectWith)(Section::Accounting);
    expect($look('Maple Worker'))->toContain('No contact matched')
        ->and($look((string) $this->employee->id))->toContain('No contact matched')->not->toContain('Maple Worker')
        ->and($look('Maple'))->toContain('Maple Customer')->not->toContain('Maple Worker');

    ($this->connectWith)(Section::Accounting, Section::Employees);
    expect($look('Maple Worker'))->not->toContain('No contact matched')
        ->and($look('Maple'))->toContain('Maple Worker');
});

it('does not name a contact of another kind looked up by its id', function () {
    ($this->connectWith)(Section::Customers);

    $text = (string) (new CustomerPaymentsTool)->handle(new Request(['customer' => (string) $this->employee->id]))->content();

    expect($text)->toContain('No customer matched')->not->toContain('Maple Worker');
});
