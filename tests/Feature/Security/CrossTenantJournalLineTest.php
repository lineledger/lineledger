<?php

use App\Concerns\BelongsToCompany;
use App\Concerns\RefusesRouteBinding;
use App\Enums\AccountType;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;

/*
 * Journal and document lines carry no company_id, so no scope stands between a
 * line's id and another organization's row.
 */

beforeEach(function () {
    $this->victim = Company::factory()->create();
    postEntry($this->victim, '2026-06-01', [
        ['account' => acctOfType($this->victim, AccountType::Asset), 'debit' => 123456],
        ['account' => acctOfType($this->victim, AccountType::Income), 'credit' => 123456],
    ]);
    $entry = JournalEntry::withoutGlobalScopes()->where('company_id', $this->victim->id)->firstOrFail();
    $this->line = JournalLine::query()->where('journal_entry_id', $entry->id)->where('debit_cents', 123456)->firstOrFail();
    JournalLine::query()->whereKey($this->line->id)->update(['memo' => 'SECRET payee']);

    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('does not answer with another organization\'s line', function (string $page, string $method) {
    Livewire::actingAs($this->owner)
        ->test($page, ['company' => $this->company])
        ->call($method, $this->line->id)
        ->assertNotFound();
})->with([
    ['pages::reports.transactions', 'lineMemo'],
    ['pages::reports.transactions', 'lineName'],
    ['pages::reports.transactions', 'groupKeyFor'],
    ['pages::reports.transactions', 'hidesLine'],
    ['pages::banking.register', 'lineMemo'],
    ['pages::banking.register', 'hidesLine'],
]);

it('does not add up another organization\'s lines', function () {
    Livewire::actingAs($this->owner)
        ->test('pages::reports.unattributed-ar', ['company' => $this->company])
        ->set('selected', [$this->line->id => true])
        ->assertSeeHtml('data-test="selected-total"')
        ->assertDontSee('1,234.56')
        ->tap(fn ($page) => expect($page->instance()->selectedTotal())->toBe(0));
});

it('has no page method that takes a model nothing scopes', function () {
    $violations = [];
    $methods = 0;

    foreach (Finder::create()->files()->in(resource_path('views'))->name('⚡*.blade.php') as $file) {
        $source = $file->getContents();

        preg_match_all('/^use (App\\\\Models\\\\[A-Za-z0-9_\\\\]+)(?: as (\w+))?;/m', $source, $imports, PREG_SET_ORDER);
        $models = [];
        foreach ($imports as $import) {
            $models[$import[2] ?? class_basename($import[1])] = $import[1];
        }

        preg_match_all('/public function (\w+)\(([^)]*)\)/', $source, $declared, PREG_SET_ORDER);

        foreach ($declared as [, $method, $parameters]) {
            if (in_array($method, ['mount', 'boot', 'render'], true)) {
                continue; // resolved by the route, not by the client
            }

            preg_match_all('/(?:^|,)\s*\??\\\\?([A-Za-z0-9_\\\\]+)\s+\$/', $parameters, $types);

            foreach ($types[1] as $type) {
                $class = $models[$type] ?? (str_starts_with($type, 'App\\Models\\') ? $type : null);

                if ($class === null || ! is_subclass_of($class, Model::class)) {
                    continue;
                }

                $methods++;
                $traits = class_uses_recursive($class);

                if (! in_array(BelongsToCompany::class, $traits, true) && ! in_array(RefusesRouteBinding::class, $traits, true)) {
                    $violations[] = $file->getRelativePathname()."::{$method}({$type})";
                }
            }
        }
    }

    expect($violations)->toBe([])
        ->and($methods)->toBeGreaterThan(10);
});

it('gives every line table a model that a client cannot name by id', function () {
    foreach (glob(app_path('Models/*.php')) as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        $traits = class_uses_recursive($class);

        if (! preg_match('/(Line|Application|Component)$/', $class) || in_array(BelongsToCompany::class, $traits, true)) {
            continue;
        }

        expect(in_array(RefusesRouteBinding::class, $traits, true))->toBeTrue($class.' needs RefusesRouteBinding.');
    }
});

it('constrains every query a page makes on a line table', function () {
    $violations = [];

    foreach (Finder::create()->files()->in(resource_path('views'))->name('⚡*.blade.php') as $file) {
        $source = $file->getContents();
        preg_match_all("/DB::table\(\s*'(journal_lines|\w+_line_items|(?:invoice|bill|cheque|credit_memo|deposit|expense|estimate|purchase_order|sales_order|sales_receipt|stock_adjustment|tax_return|vendor_credit)_lines|receipt_applications|bill_payment_applications)\b[^;]*;/", $source, $queries, PREG_OFFSET_CAPTURE);

        foreach ($queries[0] as [$query, $offset]) {
            // Or keyed on one record the page resolved through its organization.
            if (! str_contains($query, 'company_id') && ! preg_match('/where\(\'\w+_id\', \$\w+->id\)/', $query)) {
                $violations[] = $file->getRelativePathname().':'.(substr_count($source, "\n", 0, $offset) + 1);
            }
        }
    }

    expect($violations)->toBe([]);
});
