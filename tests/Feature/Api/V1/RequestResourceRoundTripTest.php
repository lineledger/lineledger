<?php

use App\Enums\AccountType;
use App\Enums\ItemType;
use App\Enums\SalesReceiptStatus;
use App\Enums\TaxReturnAdjustmentKind;
use App\Http\Requests\Api\V1\AcceptsMetadata;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\CustomerReceipt;
use App\Models\Item;
use App\Models\SalesReceipt;
use App\Models\TaxAgency;
use App\Models\TaxReturnAdjustment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Route;

/*
 * Guard rail: the API returns every field it accepts.
 *
 * The guide tells clients to read a record, change it and send it back whole,
 * because an update replaces the record. A field a request accepts but the
 * resource never returns breaks that: the client can't send back what it was
 * never shown, so the update clears it. Contacts lost account_no and
 * default_expense_account_id that way until 1.6.0.
 *
 * For every Store…Request and Update…Request under App\Http\Requests\Api\V1
 * this compares the fields the rules accept with the fields the matching
 * resource returns: top-level fields, the fields of a nested object such as
 * billing_address, and the fields of each line, application and adjustment.
 * A new resource is picked up by its file name.
 */

/**
 * Inputs that are deliberately not echoed, each with the reason. `*` applies to
 * every resource. An entry that stops being needed fails the last test below.
 */
const ROUND_TRIP_WRITE_ONLY = [
    '*' => [
        'post' => 'an instruction (false leaves a draft), not a stored field; status says what happened',
    ],
    'Item' => [
        'opening_qty' => 'opening stock, booked once as a stock movement; qty_on_hand reports the result',
        'opening_cost_cents' => 'the unit cost of that opening stock; unit_cost_cents reports the result',
    ],
    'BankReconciliation' => [
        'service_charge' => 'an object on create only; returned flat as service_charge_cents, _date and _account_id',
        'interest_earned' => 'an object on create only; returned flat as interest_earned_cents, _date and _account_id',
    ],
];

/**
 * Whether the fields of line and application arrays (`lines.*.quantity`) are
 * compared too. Each record then carries one blank line, application and
 * adjustment to read the fields from (see roundTripRecord()).
 */
const ROUND_TRIP_COMPARES_LINES = true;

/**
 * Line fields that come back under another name, each with the reason.
 */
const ROUND_TRIP_LINE_RENAMED = [
    'SalesOrder' => [
        // The rule is still on `quantity`, so the names still differ here. The
        // round trip holds all the same: SalesOrderLineRules::acceptQtyOrdered()
        // takes the qty_ordered a read returned as the quantity when quantity is
        // left out (SalesLineFieldsTest sends an order back as read).
        'lines.*.quantity' => 'returned as qty_ordered, beside qty_invoiced and qty_backordered, and taken back under that name',
    ],
];

/**
 * Every API resource that has a Store request: its name (`Invoice`). Read
 * from the folder itself, as Pest builds datasets before the app boots.
 *
 * @return list<string>
 */
function roundTripResources(): array
{
    $names = array_map(
        fn (string $file): string => substr(basename($file, 'Request.php'), strlen('Store')),
        glob(dirname(__DIR__, 4).'/app/Http/Requests/Api/V1/Store*Request.php') ?: [],
    );

    sort($names);

    return $names;
}

/**
 * The field paths a resource's Store and Update rules accept, lists written
 * as `*`: `memo`, `billing_address.line1`, `lines.*.quantity`.
 *
 * @return list<string>
 */
function roundTripAccepted(string $resource): array
{
    $paths = [];

    foreach (['Store' => 'POST', 'Update' => 'PATCH'] as $verb => $method) {
        $class = "App\\Http\\Requests\\Api\\V1\\{$verb}{$resource}Request";

        if (! class_exists($class)) {
            continue;
        }

        /** @var FormRequest $request */
        $request = $class::create('/record', $method);
        $request->setContainer(app());

        // Update rules read the record off the route (`$this->route('invoice')`).
        $route = (new Route([$method], '{record}', []))->bind($request);
        $route->setParameter(lcfirst($resource), roundTripRecord($resource));
        $request->setRouteResolver(fn (): Route => $route);

        array_push($paths, ...array_keys($request->rules()));

        // Accepted by a trait beside the rules, which keeps it out of validated().
        if (in_array(AcceptsMetadata::class, class_uses_recursive($class), true)) {
            $paths[] = 'metadata';
        }
    }

    // A list of plain values (`marked_line_ids.*`) is its parent field.
    $paths = array_map(fn (string $path): string => (string) preg_replace('/\.\*$/', '', $path), $paths);

    return array_values(array_unique($paths));
}

/**
 * A record to render the resource from. A blank model is enough to list the
 * fields a resource returns, except where the resource reads through a cast
 * that can't be null, or returns a nested object only when there is one.
 */
function roundTripRecord(string $resource): Model
{
    $record = match ($resource) {
        'Account' => Account::query()->where('type', AccountType::Asset->value)->firstOrFail(),
        'Item' => new Item(['type' => ItemType::Service]),
        'Receipt' => new CustomerReceipt,
        'SalesReceipt' => new SalesReceipt(['status' => SalesReceiptStatus::Draft]),
        'TaxAgency' => new TaxAgency(['flat_rate_scheme' => ['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]], 'left_on' => null]]),
        default => new ("App\\Models\\{$resource}"),
    };

    if (ROUND_TRIP_COMPARES_LINES) {
        foreach (['lines', 'applications', 'adjustments'] as $relation) {
            if (method_exists($record, $relation)) {
                $line = $record->{$relation}()->getRelated()->newInstance();
                $record->setRelation($relation, new Collection([$line instanceof TaxReturnAdjustment ? $line->forceFill(['kind' => TaxReturnAdjustmentKind::cases()[0]]) : $line]));
            }
        }
    }

    return $record;
}

/**
 * The field paths a resource returns, in the same notation.
 *
 * @return list<string>
 */
function roundTripReturned(string $resource): array
{
    /** @var class-string<JsonResource> $class */
    $class = "App\\Http\\Resources\\Api\\V1\\{$resource}Resource";

    $flatten = function (mixed $value, string $prefix) use (&$flatten): array {
        if (! is_array($value) || $value === []) {
            return [];
        }

        $paths = [];
        foreach ($value as $key => $child) {
            $path = $prefix.(is_int($key) ? '*' : $key);
            $paths[] = $path;
            array_push($paths, ...$flatten($child, $path.'.'));
        }

        return $paths;
    };

    return array_values(array_unique($flatten((new $class(roundTripRecord($resource)))->toArray(request()), '')));
}

/**
 * The accepted paths the resource doesn't return and that aren't write-only.
 * A path under a write-only or list-valued parent is covered by the parent.
 *
 * @return list<string>
 */
function roundTripMissing(string $resource): array
{
    $writeOnly = array_keys((ROUND_TRIP_WRITE_ONLY['*'] ?? []) + (ROUND_TRIP_WRITE_ONLY[$resource] ?? []));
    $renamed = array_keys(ROUND_TRIP_LINE_RENAMED[$resource] ?? []);
    $returned = roundTripReturned($resource);

    return array_values(array_filter(roundTripAccepted($resource), function (string $path) use ($writeOnly, $renamed, $returned): bool {
        if (in_array(explode('.', $path)[0], $writeOnly, true) || in_array($path, $renamed, true)) {
            return false;
        }

        if (! ROUND_TRIP_COMPARES_LINES && str_contains($path, '*')) {
            return false;
        }

        return ! in_array($path, $returned, true);
    }));
}

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('returns every field a resource\'s requests accept', function (string $resource) {
    expect(roundTripMissing($resource))->toBe([], "{$resource}: accepted by the request but never returned by {$resource}Resource. Return it, or list it with the reason in ROUND_TRIP_WRITE_ONLY (an input that is deliberately not echoed) or ROUND_TRIP_LINE_RENAMED (a line field returned under another name).");
})->with(fn () => roundTripResources());

it('covers every API resource, and reads real rules and real fields', function () {
    $resources = roundTripResources();

    // Each request file has a resource and a model behind it; a rename that
    // stopped the scan from finding them mustn't read as a pass.
    expect(count($resources))->toBeGreaterThanOrEqual(25)
        ->and($resources)->toContain('SalesReceipt', 'WebhookEndpoint');

    foreach ($resources as $resource) {
        expect(class_exists("App\\Http\\Resources\\Api\\V1\\{$resource}Resource"))->toBeTrue("{$resource}Resource")
            ->and(roundTripAccepted($resource))->not->toBeEmpty()
            ->and(roundTripAccepted($resource))->toContain('metadata')
            ->and(roundTripReturned($resource))->toContain('id', 'metadata', 'row_version');
    }

    // A sale as another system charged it (1.6.0): each of these is taken and
    // given back by every document that posts sales tax.
    foreach (['Invoice', 'SalesReceipt', 'CreditMemo'] as $resource) {
        foreach (['prices_include_tax', 'lines.*.tax_override_cents', 'lines.*.secondary_tax_override_cents', 'lines.*.line_discount_cents'] as $field) {
            expect(roundTripAccepted($resource))->toContain($field)
                ->and(roundTripReturned($resource))->toContain($field);
        }
    }

    // So does a bill line, which the web form saves with these.
    foreach (['line_discount_pct', 'line_discount_cents', 'tax_override_cents', 'secondary_tax_override_cents', 'class_id', 'location_id'] as $field) {
        expect(roundTripAccepted('Bill'))->toContain("lines.*.{$field}")
            ->and(roundTripReturned('Bill'))->toContain("lines.*.{$field}");
    }

    // And the tags the web forms save on the lines of a journal entry, a cheque and a stock adjustment (#552, #548, #569).
    foreach (['JournalEntry' => ['class_id', 'location_id', 'fund_id'], 'Cheque' => ['class_id', 'location_id'], 'StockAdjustment' => ['class_id', 'location_id']] as $resource => $fields) {
        foreach ($fields as $field) {
            expect(roundTripAccepted($resource))->toContain("lines.*.{$field}")
                ->and(roundTripReturned($resource))->toContain("lines.*.{$field}");
        }
    }

    // The scan sees nested objects and lines, and would see the bug it was written for.
    expect(roundTripAccepted('Contact'))->toContain('account_no', 'default_expense_account_id', 'billing_address.line1')
        ->and(roundTripReturned('Contact'))->toContain('account_no', 'default_expense_account_id', 'billing_address.line1', 'shipping_address.country')
        ->and(roundTripAccepted('Invoice'))->toContain('lines.*.quantity')
        ->and(roundTripReturned('Invoice'))->toContain('lines.*.quantity', 'lines.*.id')
        ->and(roundTripReturned('Receipt'))->toContain('applications.*.invoice_id')
        // A sales line's discount, dates and tags (1.6.0), on a resource added the same release.
        ->and(roundTripAccepted('SalesReceipt'))->toContain('contact_id', 'currency_code', 'lines.*.line_discount_pct', 'lines.*.service_date', 'lines.*.fund_id')
        ->and(roundTripReturned('SalesReceipt'))->toContain('deposit_id', 'lines.*.line_discount_pct', 'lines.*.line_discount_cents', 'lines.*.service_date', 'lines.*.fund_id')
        ->and(roundTripAccepted('Invoice'))->toContain('document_discount_pct', 'lines.*.line_markup_pct', 'lines.*.class_id')
        ->and(roundTripAccepted('Deposit'))->toContain('lines.*.sales_receipt_id', 'lines.*.class_id')
        ->and(roundTripReturned('Deposit'))->toContain('lines.*.sales_receipt_id', 'lines.*.customer_receipt_id')
        ->and(roundTripReturned('TaxReturn'))->toContain('adjustments.*.kind')
        // A webhook endpoint returns all it accepts. Its signing secret is no
        // input: the server makes it and shows it on create and rotate only,
        // so there is nothing write-only to list for it.
        ->and(roundTripAccepted('WebhookEndpoint'))->toEqualCanonicalizing(['url', 'description', 'events', 'status', 'metadata'])
        ->and(roundTripReturned('WebhookEndpoint'))->toContain('url', 'description', 'events', 'status', 'paused_reason', 'failing_since')
        ->and(roundTripReturned('WebhookEndpoint'))->not->toContain('secret')
        ->and(ROUND_TRIP_COMPARES_LINES)->toBeTrue();
});

it('keeps the write-only list to inputs that are accepted and really not returned', function () {
    $stale = [];

    foreach (ROUND_TRIP_WRITE_ONLY as $resource => $fields) {
        foreach ($resource === '*' ? roundTripResources() : [$resource] as $name) {
            $accepted = array_map(fn (string $path): string => explode('.', $path)[0], roundTripAccepted($name));
            $returned = roundTripReturned($name);

            foreach (array_keys($fields) as $field) {
                if ($resource !== '*' && ! in_array($field, $accepted, true)) {
                    $stale[] = "{$name}.{$field} is no longer accepted";
                }

                if (in_array($field, $accepted, true) && in_array($field, $returned, true)) {
                    $stale[] = "{$name}.{$field} is returned now";
                }
            }
        }
    }

    if (ROUND_TRIP_COMPARES_LINES) {
        foreach (ROUND_TRIP_LINE_RENAMED as $name => $paths) {
            foreach (array_keys($paths) as $path) {
                if (! in_array($path, roundTripAccepted($name), true) || in_array($path, roundTripReturned($name), true)) {
                    $stale[] = "{$name} {$path} no longer needs its entry";
                }
            }
        }
    }

    expect($stale)->toBe([]);
});

// ---- the round trip itself ---------------------------------------------------

it('keeps a customer\'s account number and default expense account through read, change, send back whole', function () {
    $expense = Account::query()->where('type', AccountType::Expense->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $h = ['Authorization' => "Bearer {$plain}"];

    $created = $this->postJson('/api/v1/customers', [
        'display_name' => 'Acme Studios',
        'account_no' => 'WC-1042',
        'default_expense_account_id' => $expense->id,
        'email' => 'billing@acme.example',
        'billing_address' => ['line1' => '1 Main St', 'city' => 'Victoria', 'country' => 'CA'],
    ], $h)->assertCreated()
        ->assertJsonPath('data.account_no', 'WC-1042')
        ->assertJsonPath('data.default_expense_account_id', $expense->id)
        ->json('data');

    // Read it, change one thing, send the whole record back.
    $read = $this->getJson("/api/v1/customers/{$created['id']}", $h)->assertOk()->json('data');
    expect($read['account_no'])->toBe('WC-1042')
        ->and($read['default_expense_account_id'])->toBe($expense->id);

    $updated = $this->patchJson("/api/v1/customers/{$created['id']}", ['phone' => '604-555-0142'] + $read, $h)->assertOk()->json('data');

    $unchanged = fn (array $contact): array => array_diff_key($contact, array_flip(['phone', 'row_version', 'updated_at']));

    expect($updated['phone'])->toBe('604-555-0142')
        ->and($unchanged($updated))->toBe($unchanged($read));

    // The list returns them too.
    $this->getJson('/api/v1/customers', $h)->assertOk()
        ->assertJsonPath('data.0.account_no', 'WC-1042')
        ->assertJsonPath('data.0.default_expense_account_id', $expense->id);

    // Left out of an update, they are cleared like any other field: the reason they must be returned.
    $this->patchJson("/api/v1/customers/{$created['id']}", ['display_name' => 'Acme Studios'], $h)->assertOk()
        ->assertJsonPath('data.account_no', null)
        ->assertJsonPath('data.default_expense_account_id', null);
});
