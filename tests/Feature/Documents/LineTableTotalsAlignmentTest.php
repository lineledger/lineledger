<?php

use App\Models\Company;
use App\Models\InvoiceSetting;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The totals under a document form's lines (Subtotal, Tax, Total) sit in the
 * table's footer, whose label cell spans every column before the amount. That
 * span has to follow the optional columns (Class, Location, Business %, and the
 * fields a sales form can hide), or the figures land under the wrong heading.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * Check every footer figure of the form's line table is in the last headed
 * column (Amount or Total), and return that table's headings.
 *
 * @return list<string>
 */
function expectLineTotalsUnderAmount(Testable $form, string $context): array
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8"?>'.$form->html());
    $xpath = new DOMXPath($document);

    $tables = $xpath->query('//table[thead and tfoot]');
    expect($tables->length)->toBe(1, "{$context}: one line table with totals");
    $table = $tables->item(0);

    $headings = [];
    foreach ($xpath->query('./thead/tr/th', $table) as $heading) {
        $headings[] = trim((string) preg_replace('/\s+/u', ' ', $heading->textContent));
    }

    // The last heading is the blank one over the remove button.
    $amountColumn = count($headings) - 2;
    $context .= ' ['.implode(', ', $headings).']';

    expect($headings[$amountColumn])->toBeIn(['Amount', 'Total'], $context);

    $rows = $xpath->query('./tfoot/tr', $table);
    expect($rows->length)->toBeGreaterThan(0);

    foreach ($rows as $row) {
        $cells = $xpath->query('./td', $row);
        $label = $cells->item(0);

        expect((int) $label->getAttribute('colspan'))->toBe($amountColumn, $context.' '.trim($label->textContent))
            ->and($cells->length)->toBe(3, $context);
    }

    return $headings;
}

it('keeps the totals under the amount whichever optional columns a form shows', function (string $page, bool $dimensions, bool $businessUse) {
    foreach ($dimensions ? [[false, false], [true, false], [false, true], [true, true]] : [[false, false]] as [$classes, $locations]) {
        foreach ($businessUse ? [false, true] : [false] as $business) {
            $this->company->forceFill(['features_classes' => $classes, 'features_locations' => $locations])->save();
            $this->company->setBusinessUseTracking($business);

            $headings = expectLineTotalsUnderAmount(
                Livewire::test("pages::{$page}.form", ['company' => $this->company->fresh()]),
                $page,
            );

            expect(in_array('Class', $headings, true))->toBe($classes)
                ->and(in_array('Location', $headings, true))->toBe($locations)
                ->and(in_array('Business %', $headings, true))->toBe($business);
        }
    }
})->with([
    'bill' => ['bills', true, true],
    'expense' => ['expenses', true, true],
    'cheque' => ['cheques', true, true],
    'reimbursement' => ['reimbursements', false, true],
    'purchase order' => ['purchase-orders', true, false],
    'vendor credit' => ['vendor-credits', true, false],
    'sales order' => ['sales-orders', true, false],
    'sales receipt' => ['sales-receipts', false, false],
    'recurring document' => ['recurring', false, false],
    'invoice template' => ['invoice-templates', true, false],
]);

it('keeps the totals under the amount whichever fields a sales form hides', function (string $page) {
    $this->company->forceFill(['features_classes' => true, 'features_locations' => true])->save();

    $columns = array_values(array_filter(
        array_keys(InvoiceSetting::defaults()),
        fn (string $key): bool => str_starts_with($key, 'show_') && str_ends_with($key, '_column'),
    ));

    $layouts = ['all shown' => array_fill_keys($columns, true), 'all hidden' => array_fill_keys($columns, false)];
    foreach ($columns as $column) {
        $layouts["only {$column}"] = [...$layouts['all hidden'], $column => true];
    }

    $seen = [];
    foreach ($layouts as $name => $layout) {
        InvoiceSetting::query()->updateOrCreate(['company_id' => $this->company->id], [...InvoiceSetting::defaults(), ...$layout]);

        $seen[$name] = expectLineTotalsUnderAmount(
            Livewire::test("pages::{$page}.form", ['company' => $this->company->fresh()]),
            "{$page}, {$name}",
        );
    }

    expect(count($seen['all shown']))->toBeGreaterThan(count($seen['all hidden']));
})->with(['invoices', 'estimates', 'credit-memos']);
