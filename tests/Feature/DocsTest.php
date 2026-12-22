<?php

use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

test('guests are redirected to the login page from any docs route', function () {
    $this->get('/docs')->assertRedirect(route('login'));
    $this->get(route('docs.customers'))->assertRedirect(route('login'));
});

test('the /docs URL redirects to the getting started page', function () {
    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->get('/docs')
        ->assertRedirect(route('docs.getting-started'));
});

test('authenticated users can visit each documentation page', function (string $routeName) {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route($routeName));

    $response->assertOk();
})->with([
    'docs.getting-started',
    'docs.creating-a-company',
    'docs.languages',
    'docs.united-kingdom',
    'docs.dashboard',
    'docs.deadlines',
    'docs.insights',
    'docs.banking',
    'docs.fundraising',
    'docs.customers',
    'docs.members',
    'docs.estimates',
    'docs.sales-orders',
    'docs.recurring',
    'docs.sales-receipts',
    'docs.customer-portal',
    'docs.vendors',
    'docs.purchase-orders',
    'docs.inventory',
    'docs.employees',
    'docs.employee-portal',
    'docs.payroll',
    'docs.accounting',
    'docs.opening-balances',
    'docs.fixed-assets',
    'docs.multi-currency',
    'docs.reports',
    'docs.budgets',
    'docs.tax-returns',
    'docs.documents',
    'docs.inbox',
    'docs.lists',
    'docs.settings',
    'docs.users-and-roles',
    'docs.migration',
    'docs.api',
    'docs.mcp',
    'docs.self-hosting',
    'docs.site-administration',
]);

test('the docs nav lists every topic on a page', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('docs.getting-started'));

    $response->assertOk();

    foreach (['Getting started', 'Create an organization', 'Languages', 'United Kingdom & VAT', 'Dashboard', 'Deadlines', 'Insights', 'Banking', 'Fundraising', 'Customers', 'Members', 'Estimates', 'Sales orders', 'Recurring', 'Sales receipts', 'Customer portal', 'Purchases', 'Vendors', 'Purchase orders', 'Inventory', 'Employees', 'Employee portal', 'Payroll', 'Accounting', 'Opening balances', 'Fixed assets', 'Multi-currency', 'Reports', 'Budgets', 'Tax returns', 'Documents', 'Inbox', 'Settings & administration', 'Lists', 'Settings', 'Users and roles', 'Import from QuickBooks', 'API', 'AI assistants (MCP)', 'Self-hosting & upgrades', 'Site administration'] as $label) {
        $response->assertSeeText($label);
    }
});

test('the customers page renders the step-by-step manual format', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('docs.customers'));

    $response->assertOk();
    $response->assertSeeText('To create an invoice:');
    $response->assertSeeText('To record a payment:');
    $response->assertSee('docs/screenshots/customers/', false);
});

test('the payroll page renders the step-by-step manual format', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('docs.payroll'));

    $response->assertOk();
    $response->assertSeeText('To run payroll:');
    $response->assertSeeText('Quebec payroll');
    $response->assertSee('docs/screenshots/payroll/', false);
});

test('the creating a company page renders the wizard walkthrough', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('docs.creating-a-company'));

    $response->assertOk();
    $response->assertSeeText('To create an organization:');
    $response->assertSeeText('Sole proprietorship');
    $response->assertSeeText('Corporation');
    $response->assertSeeText('Non-profit corporation');
    $response->assertSeeText('Unincorporated association');
    $response->assertSee('docs/screenshots/creating-a-company/', false);
});

test('the members page renders the step-by-step manual format', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('docs.members'));

    $response->assertOk();
    $response->assertSeeText('To add a member:');
    $response->assertSee('docs/screenshots/members/', false);
});

test('the users and roles page covers roles, invitations, and the permission report', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('docs.users-and-roles'));

    $response->assertOk();
    $response->assertSeeText('To invite a user:');
    $response->assertSeeText('To create a role:');
    $response->assertSeeText('Permission access by roles');
    $response->assertSeeText('Full Access');
});

test('every screenshot referenced by a docs page exists on disk', function () {
    $pages = File::glob(resource_path('views/pages/docs/*.blade.php'));

    expect($pages)->not->toBeEmpty();

    foreach ($pages as $page) {
        preg_match_all("/asset\\('(docs\\/screenshots\\/[^']+)'\\)/", File::get($page), $matches);

        foreach ($matches[1] as $relativePath) {
            expect(File::exists(public_path($relativePath)))
                ->toBeTrue("Missing screenshot referenced in {$page}: public/{$relativePath}");
        }
    }
});

test('the languages page covers the interface, document, and customer languages', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('docs.languages'));

    $response->assertOk();
    $response->assertSeeText('To change your interface language:');
    $response->assertSeeText('Document language');
    $response->assertSee('docs/screenshots/languages/', false);
});

test('the united kingdom page covers VAT numbers and the nine-box return', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('docs.united-kingdom'));

    $response->assertOk();
    $response->assertSeeText('The VAT Return report');
    $response->assertSeeText('Making Tax Digital');
    $response->assertSee('docs/screenshots/united-kingdom/', false);
});

test('headings, captions and alt text are escaped once, in both languages', function (string $locale) {
    $user = User::factory()->create(['locale' => $locale]);
    $this->actingAs($user);

    $doubled = collect(Route::getRoutes()->getRoutesByName())
        ->keys()
        ->filter(fn (string $name) => str_starts_with($name, 'docs.'))
        ->filter(fn (string $name) => Route::getRoutes()->getByName($name)->parameterNames() === [])
        ->filter(fn (string $name) => preg_match('/&amp;(amp|quot|#0?39);/', $this->get(route($name))->getContent()) === 1)
        ->values()
        ->all();

    expect($doubled)->toBe([]);
})->with(['en', 'fr']);
