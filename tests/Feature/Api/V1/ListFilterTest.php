<?php

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\ItemType;
use App\Enums\PredefinedRole;
use App\Http\Api\ListConfig;
use App\Http\Api\ListFilter;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\SalesOrder;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Models\Transfer;
use App\Support\Access\ApiRoutePermissionMap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/*
 * The exact-match filters each /api/v1 list declares in ListConfig. Every
 * request here is also checked against the spec (tests/Pest.php), so a filter
 * the spec doesn't document, or documents differently, fails too.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    // Rows made straight through Eloquent, inside the organization.
    $this->inCompany = function (Closure $make): mixed {
        app()->instance('current_company', $this->company);
        $result = $make();
        app()->forgetInstance('current_company');

        return $result;
    };

    $this->names = fn (string $uri, string $field = 'display_name'): array => $this->getJson($uri, $this->h)->assertOk()->json("data.*.{$field}");

    // A draft on any of the numbered lists, straight through Eloquent: its id.
    $this->draft = fn (string $resource, array $own): int => ($this->inCompany)(function () use ($resource, $own): int {
        $contact = fn (): int => Contact::query()->firstOrCreate(['display_name' => 'Acme'], ['is_customer' => true, 'is_vendor' => true])->id;
        $agency = fn (): int => TaxAgency::query()->firstOrFail()->id;
        $card = fn (): int => Account::query()->where('subtype', AccountSubtype::CreditCard->value)->firstOrFail()->id;
        $period = ['period_start' => '2026-04-01', 'period_end' => '2026-05-20'];
        $day = '2026-05-20';

        [$model, $attributes] = match ($resource) {
            'invoices' => [Invoice::class, ['contact_id' => $contact(), 'invoice_date' => $day, 'due_date' => $day]],
            'sales-orders' => [SalesOrder::class, ['contact_id' => $contact(), 'order_date' => $day]],
            'receipts' => [CustomerReceipt::class, ['contact_id' => $contact(), 'receipt_date' => $day, 'deposit_to_account_id' => $this->bank->id]],
            'sales-receipts' => [SalesReceipt::class, ['receipt_date' => $day, 'deposit_to_account_id' => $this->bank->id]],
            'credit-memos' => [CreditMemo::class, ['contact_id' => $contact(), 'credit_memo_date' => $day]],
            'bills' => [Bill::class, ['contact_id' => $contact(), 'bill_date' => $day, 'due_date' => $day]],
            'bill-payments' => [BillPayment::class, ['contact_id' => $contact(), 'payment_date' => $day, 'paid_from_account_id' => $this->bank->id]],
            'cheques' => [Cheque::class, ['bank_account_id' => $this->bank->id, 'cheque_date' => $day, 'payee_name' => 'Acme']],
            'deposits' => [Deposit::class, ['bank_account_id' => $this->bank->id, 'deposit_date' => $day]],
            'transfers' => [Transfer::class, ['from_account_id' => $this->bank->id, 'to_account_id' => $card(), 'transfer_date' => $day]],
            'journal-entries' => [JournalEntry::class, ['entry_date' => $day]],
            'assets' => [Asset::class, Asset::factory()->make()->getAttributes()],
            'stock-adjustments' => [StockAdjustment::class, ['adjustment_date' => $day, 'reason' => 'recount']],
            'tax-returns' => [TaxReturn::class, ['tax_agency_id' => $agency()] + $period],
            'tax-return-payments' => [TaxReturnPayment::class, [
                'tax_return_id' => TaxReturn::query()->firstOrCreate(['tax_return_no' => 'TR-1'], ['tax_agency_id' => $agency()] + $period)->id,
                'payment_date' => $day, 'direction' => 'outgoing', 'bank_account_id' => $this->bank->id,
            ]],
        };

        $record = (new $model)->forceFill($own + $attributes);
        $record->saveOrFail();

        return (int) $record->getKey();
    });
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

// ---- accounts ---------------------------------------------------------------

it('filters accounts by one type, and by several separated by commas', function () {
    $types = fn (string $query): array => array_values(array_unique(($this->names)("/api/v1/accounts?per_page=100&{$query}", 'type')));

    expect($types('type=income'))->toBe([AccountType::Income->value])
        ->and($types('type=income,expense'))->toEqualCanonicalizing([AccountType::Income->value, AccountType::Expense->value])
        ->and($types('type=income,income'))->toBe([AccountType::Income->value]);

    // Every income account, and nothing else: the count matches the table.
    $expected = ($this->inCompany)(fn () => Account::query()->where('type', AccountType::Income->value)->count());
    $this->getJson('/api/v1/accounts?type=income', $this->h)->assertOk()->assertJsonPath('meta.total', $expected);
});

it('filters accounts by subtype and by whether they are active', function () {
    ($this->inCompany)(fn () => $this->bank->update(['is_active' => false]));

    $subtypes = array_values(array_unique(($this->names)('/api/v1/accounts?subtype=bank,credit_card&per_page=100', 'subtype')));
    expect($subtypes)->toEqualCanonicalizing([AccountSubtype::Bank->value, AccountSubtype::CreditCard->value]);

    expect(($this->names)('/api/v1/accounts?is_active=false', 'code'))->toBe([$this->bank->code])
        ->and(($this->names)('/api/v1/accounts?subtype=bank&is_active=true', 'code'))->not->toContain($this->bank->code)
        ->and(($this->names)('/api/v1/accounts?subtype=bank&is_active=0', 'code'))->toBe([$this->bank->code])
        ->and(($this->names)('/api/v1/accounts?subtype=bank&is_active=1', 'code'))->not->toContain($this->bank->code);
});

it('combines account filters with search, sort and paging', function () {
    $expected = ($this->inCompany)(fn () => Account::query()
        ->where('type', AccountType::Expense->value)
        ->where('name', 'like', '%e%')
        ->orderByDesc('name')
        ->pluck('name')
        ->all());

    expect(count($expected))->toBeGreaterThan(2);

    $first = $this->getJson('/api/v1/accounts?type=expense&search=e&sort=name&direction=desc&per_page=2', $this->h)->assertOk();
    $second = $this->getJson('/api/v1/accounts?type=expense&search=e&sort=name&direction=desc&per_page=2&page=2', $this->h)->assertOk();

    expect($first->json('meta.total'))->toBe(count($expected))
        ->and($first->json('data.*.name'))->toBe(array_slice($expected, 0, 2))
        ->and($second->json('data.*.name'))->toBe(array_slice($expected, 2, 2))
        // The pager's links keep the filters.
        ->and($first->json('links.next'))->toContain('type=expense');
});

// ---- contacts ---------------------------------------------------------------

it('filters customers by email, whatever its letter case, and only on the whole address', function () {
    ($this->inCompany)(function () {
        Contact::create(['display_name' => 'Ada', 'is_customer' => true, 'email' => 'Ada@Example.com']);
        Contact::create(['display_name' => 'Adam', 'is_customer' => true, 'email' => 'adam@example.com']);
        Contact::create(['display_name' => 'Supplier Ada', 'is_vendor' => true, 'email' => 'ada@example.com']);
    });

    expect(($this->names)('/api/v1/customers?email=ada@example.com'))->toBe(['Ada'])
        ->and(($this->names)('/api/v1/customers?email=ADA@EXAMPLE.COM'))->toBe(['Ada'])
        ->and(($this->names)('/api/v1/customers?email=ada@example'))->toBe([])
        // An underscore or a percent sign is itself, not a wildcard.
        ->and(($this->names)('/api/v1/customers?email=ad_@example.com'))->toBe([])
        ->and(($this->names)('/api/v1/customers?email='.urlencode('%@example.com')))->toBe([])
        // Each role's list filters its own contacts.
        ->and(($this->names)('/api/v1/vendors?email=ada@example.com'))->toBe(['Supplier Ada']);
});

it('filters customers, vendors and employees by account number, on the whole value', function () {
    ($this->inCompany)(function () {
        Contact::create(['display_name' => 'Ada', 'is_customer' => true, 'account_no' => 'WC-1042']);
        Contact::create(['display_name' => 'Bob', 'is_customer' => true, 'account_no' => 'WC-10421']);
        Contact::create(['display_name' => 'No number', 'is_customer' => true]);
        Contact::create(['display_name' => 'Supplier', 'is_vendor' => true, 'account_no' => 'WC-1042']);
        Contact::create(['display_name' => 'Erin', 'is_employee' => true, 'account_no' => 'E-7']);
    });

    expect(($this->names)('/api/v1/customers?account_no=WC-1042'))->toBe(['Ada'])
        ->and(($this->names)('/api/v1/customers?account_no=wc-1042'))->toBe(['Ada'])
        ->and(($this->names)('/api/v1/customers?account_no=WC-104'))->toBe([])
        ->and(($this->names)('/api/v1/vendors?account_no=WC-1042'))->toBe(['Supplier'])
        ->and(($this->names)('/api/v1/employees?account_no=E-7'))->toBe(['Erin']);
});

it('matches an account number that has accented capitals in it', function () {
    // SQLite's LOWER() leaves É alone, so the value must be lowered the same way.
    ($this->inCompany)(fn () => Contact::create(['display_name' => 'Café', 'is_customer' => true, 'account_no' => 'CAFÉ-250']));

    expect(($this->names)('/api/v1/customers?account_no='.urlencode('CAFÉ-250')))->toBe(['Café']);
});

it('filters contacts by whether they are active', function () {
    ($this->inCompany)(function () {
        Contact::create(['display_name' => 'Current', 'is_customer' => true]);
        Contact::create(['display_name' => 'Former', 'is_customer' => true, 'is_active' => false]);
    });

    expect(($this->names)('/api/v1/customers?is_active=true'))->toBe(['Current'])
        ->and(($this->names)('/api/v1/customers?is_active=false'))->toBe(['Former'])
        ->and(($this->names)('/api/v1/customers'))->toBe(['Current', 'Former']);
});

it('searches contacts by account number too', function () {
    ($this->inCompany)(function () {
        Contact::create(['display_name' => 'Ada', 'is_customer' => true, 'account_no' => 'WC-1042']);
        Contact::create(['display_name' => 'Bob', 'is_customer' => true, 'account_no' => 'WC-2077']);
    });

    expect(($this->names)('/api/v1/customers?search=1042'))->toBe(['Ada'])
        ->and(($this->names)('/api/v1/customers?search=WC-'))->toBe(['Ada', 'Bob']);
});

// ---- items ------------------------------------------------------------------

it('filters items by SKU, type and whether they are active', function () {
    ($this->inCompany)(function () {
        $base = ['income_account_id' => $this->income->id];
        Item::create($base + ['name' => 'Widget', 'sku' => 'WID-1', 'type' => ItemType::NonInventory]);
        Item::create($base + ['name' => 'Widget XL', 'sku' => 'WID-10', 'type' => ItemType::NonInventory, 'is_active' => false]);
        Item::create($base + ['name' => 'Setup', 'sku' => 'SVC-1', 'type' => ItemType::Service]);
        Item::create($base + ['name' => 'Delivery', 'type' => ItemType::OtherCharge]);
    });

    expect(($this->names)('/api/v1/items?sku=WID-1', 'name'))->toBe(['Widget'])
        ->and(($this->names)('/api/v1/items?sku=wid-1', 'name'))->toBe(['Widget'])
        ->and(($this->names)('/api/v1/items?sku=WID', 'name'))->toBe([])
        ->and(($this->names)('/api/v1/items?type=service', 'name'))->toBe(['Setup'])
        ->and(($this->names)('/api/v1/items?type=service,other_charge', 'name'))->toBe(['Delivery', 'Setup'])
        ->and(($this->names)('/api/v1/items?type=non_inventory&is_active=true', 'name'))->toBe(['Widget'])
        ->and(($this->names)('/api/v1/items?is_active=false', 'name'))->toBe(['Widget XL']);
});

// ---- documents that belong to a contact --------------------------------------

it('filters each contact document by contact_id', function (string $resource, bool $forVendor, Closure $body) {
    $role = $forVendor ? 'is_vendor' : 'is_customer';
    [$ours, $theirs] = ($this->inCompany)(fn () => [
        Contact::create(['display_name' => 'Ours', $role => true]),
        Contact::create(['display_name' => 'Theirs', $role => true]),
    ]);

    $create = fn (Contact $contact): int => $this->postJson("/api/v1/{$resource}", $body($this, $contact->id), $this->h)->assertCreated()->json('data.id');

    $first = $create($ours);
    $other = $create($theirs);
    $second = $create($ours);

    $this->getJson("/api/v1/{$resource}?contact_id={$ours->id}&sort=id&direction=asc", $this->h)
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.*.id', [$first, $second])
        ->assertJsonPath('data.*.contact_id', [$ours->id, $ours->id]);

    $this->getJson("/api/v1/{$resource}?contact_id={$theirs->id}", $this->h)->assertOk()->assertJsonPath('data.*.id', [$other]);

    // A well-formed id nobody has is an empty list, not an error.
    $this->getJson("/api/v1/{$resource}?contact_id=999999", $this->h)->assertOk()->assertJsonPath('meta.total', 0);

    foreach (['abc', '0', '-3', '1.5', ''] as $bad) {
        $this->getJson("/api/v1/{$resource}?contact_id={$bad}", $this->h)
            ->assertStatus(422)
            ->assertJsonPath('type', fn (string $type) => str_ends_with($type, '/validation-failed'))
            ->assertJsonValidationErrors(['contact_id']);
    }
})->with([
    'invoices' => ['invoices', false, fn (object $t, int $contact) => [
        'post' => false, 'contact_id' => $contact, 'invoice_date' => '2026-05-20',
        'lines' => [['description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $t->income->id]],
    ]],
    'sales orders' => ['sales-orders', false, fn (object $t, int $contact) => [
        'contact_id' => $contact, 'order_date' => '2026-05-20',
        'lines' => [['description' => 'Widget', 'quantity' => '2', 'unit_price_cents' => 5000, 'account_id' => $t->income->id]],
    ]],
    'credit memos' => ['credit-memos', false, fn (object $t, int $contact) => [
        'post' => false, 'contact_id' => $contact, 'credit_memo_date' => '2026-05-20',
        'lines' => [['description' => 'Refund', 'quantity' => '1', 'unit_price_cents' => 3000, 'account_id' => $t->income->id]],
    ]],
    'receipts' => ['receipts', false, fn (object $t, int $contact) => [
        'post' => false, 'contact_id' => $contact, 'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $t->bank->id, 'amount_cents' => 15000,
    ]],
    'sales receipts' => ['sales-receipts', false, fn (object $t, int $contact) => [
        'post' => false, 'contact_id' => $contact, 'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $t->bank->id,
        'lines' => [['description' => 'Order', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $t->income->id]],
    ]],
    'bills' => ['bills', true, fn (object $t, int $contact) => [
        'post' => false, 'contact_id' => $contact, 'bill_date' => '2026-05-20',
        'lines' => [['description' => 'Supplies', 'quantity' => '1', 'unit_price_cents' => 4000, 'account_id' => $t->expense->id]],
    ]],
    'bill payments' => ['bill-payments', true, fn (object $t, int $contact) => [
        'post' => false, 'contact_id' => $contact, 'payment_date' => '2026-05-20',
        'paid_from_account_id' => $t->bank->id, 'amount_cents' => 4000,
    ]],
]);

it('leaves a sales receipt with no customer out of every contact_id filter', function () {
    $customer = ($this->inCompany)(fn () => Contact::create(['display_name' => 'Ada', 'is_customer' => true]));

    $create = fn (array $extra): int => $this->postJson('/api/v1/sales-receipts', $extra + [
        'post' => false, 'receipt_date' => '2026-05-20', 'deposit_to_account_id' => $this->bank->id,
        'lines' => [['description' => 'Order', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated()->json('data.id');

    $theirs = $create(['contact_id' => $customer->id]);
    $guest = $create([]);

    // A guest checkout has no contact_id, so only the unfiltered list returns it.
    $this->getJson("/api/v1/sales-receipts?contact_id={$customer->id}", $this->h)->assertOk()->assertJsonPath('data.*.id', [$theirs]);
    $this->getJson('/api/v1/sales-receipts?sort=id&direction=asc', $this->h)->assertOk()
        ->assertJsonPath('data.*.id', [$theirs, $guest])
        ->assertJsonPath('data.1.contact_id', null);
});

it('combines contact_id with status, a date range and search', function () {
    [$ours, $theirs] = ($this->inCompany)(fn () => [
        Contact::create(['display_name' => 'Ours', 'is_customer' => true]),
        Contact::create(['display_name' => 'Theirs', 'is_customer' => true]),
    ]);

    $invoice = fn (Contact $contact, string $date, string $memo, bool $post): int => $this->postJson('/api/v1/invoices', [
        'post' => $post, 'contact_id' => $contact->id, 'invoice_date' => $date, 'memo' => $memo,
        'lines' => [['description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated()->json('data.id');

    $wanted = $invoice($ours, '2026-05-20', 'Order 77', true);
    $invoice($ours, '2026-05-20', 'Order 77', false);   // a draft
    $invoice($ours, '2026-07-01', 'Order 77', true);    // out of range
    $invoice($ours, '2026-05-21', 'Order 78', true);    // another memo
    $invoice($theirs, '2026-05-20', 'Order 77', true);  // another customer

    $this->getJson("/api/v1/invoices?contact_id={$ours->id}&status=posted&from=2026-05-01&to=2026-05-31&search=77", $this->h)
        ->assertOk()
        ->assertJsonPath('data.*.id', [$wanted]);
});

// ---- document numbers and references -------------------------------------------

it('filters every numbered list by its own number, on the whole value', function (string $resource, string $field) {
    $wanted = ($this->draft)($resource, [$field => 'WC-1042']);
    ($this->draft)($resource, [$field => 'WC-10421']);
    ($this->draft)($resource, [$field => 'OLD-WC-1042']);

    $ids = fn (string $value): array => ($this->names)("/api/v1/{$resource}?{$field}=".urlencode($value), 'id');

    expect($ids('WC-1042'))->toBe([$wanted])
        // Whatever the letter case, and ignoring spaces around the value.
        ->and($ids('wc-1042'))->toBe([$wanted])
        ->and($ids(' WC-1042 '))->toBe([$wanted])
        // Never a part of a number, and never a wildcard.
        ->and($ids('WC-104'))->toBe([])
        ->and($ids('1042'))->toBe([])
        ->and($ids('WC-1042%'))->toBe([])
        ->and($ids('WC_1042'))->toBe([])
        // Longer than the column: no record can have it.
        ->and($ids('WC-1042'.str_repeat('0', 300)))->toBe([]);

    $this->getJson("/api/v1/{$resource}?{$field}=", $this->h)->assertStatus(422)
        ->assertJsonPath("errors.{$field}.0", "The {$field} filter needs a value to match. Leave it out to list everything.");
    $this->getJson("/api/v1/{$resource}?{$field}[]=WC-1042", $this->h)->assertStatus(422)
        ->assertJsonPath("errors.{$field}.0", "The {$field} filter takes a single value.");
})->with([
    'invoices' => ['invoices', 'invoice_no'],
    'sales orders' => ['sales-orders', 'order_no'],
    'receipts' => ['receipts', 'receipt_no'],
    'sales receipts' => ['sales-receipts', 'sales_receipt_no'],
    'credit memos' => ['credit-memos', 'credit_memo_no'],
    'bills' => ['bills', 'bill_no'],
    'bill payments' => ['bill-payments', 'payment_no'],
    'cheques' => ['cheques', 'cheque_no'],
    'deposits' => ['deposits', 'deposit_no'],
    'transfers' => ['transfers', 'transfer_no'],
    'journal entries' => ['journal-entries', 'entry_no'],
    'assets' => ['assets', 'asset_no'],
    'stock adjustments' => ['stock-adjustments', 'adjustment_no'],
    'tax returns' => ['tax-returns', 'tax_return_no'],
    'tax return payments' => ['tax-return-payments', 'payment_no'],
]);

it('filters by a reference, returning every record that carries it', function (string $resource, string $field, string $number) {
    $first = ($this->draft)($resource, [$number => 'A-1', $field => 'ch_3PQ']);
    $second = ($this->draft)($resource, [$number => 'A-2', $field => 'CH_3PQ']);
    ($this->draft)($resource, [$number => 'A-3', $field => 'ch_3PQ7']);
    ($this->draft)($resource, [$number => 'A-4', $field => null]);

    $ids = fn (string $value): array => ($this->names)("/api/v1/{$resource}?sort=id&direction=asc&{$field}=".urlencode($value), 'id');

    // A reference isn't unique, so more than one record can come back.
    expect($ids('ch_3PQ'))->toBe([$first, $second])
        ->and($ids('ch_3P'))->toBe([])
        ->and($ids('ch%3PQ'))->toBe([])
        ->and($ids(str_repeat('9', 300)))->toBe([]);

    $this->getJson("/api/v1/{$resource}?{$field}=", $this->h)->assertStatus(422)->assertJsonValidationErrors([$field]);
    $this->getJson("/api/v1/{$resource}?{$field}[]=ch_3PQ", $this->h)->assertStatus(422)->assertJsonValidationErrors([$field]);
})->with([
    'receipts' => ['receipts', 'reference', 'receipt_no'],
    'sales receipts' => ['sales-receipts', 'reference', 'sales_receipt_no'],
    'bill payments' => ['bill-payments', 'reference', 'payment_no'],
    'tax return payments' => ['tax-return-payments', 'reference', 'payment_no'],
    'bills, by the vendor\'s number' => ['bills', 'vendor_reference', 'bill_no'],
]);

it('returns every cheque that shares a cheque number', function () {
    $cheques = [($this->draft)('cheques', ['cheque_no' => 'EFT']), ($this->draft)('cheques', ['cheque_no' => 'EFT'])];
    ($this->draft)('cheques', ['cheque_no' => '1001']);

    expect(($this->names)('/api/v1/cheques?cheque_no=EFT&sort=id&direction=asc', 'id'))->toBe($cheques);
});

it('combines a reference with a number, the other filters, search, sort and paging', function () {
    $sale = fn (string $no, array $own = []): int => ($this->draft)('sales-receipts', $own + ['sales_receipt_no' => $no, 'reference' => 'batch-7', 'memo' => 'web']);

    $customer = ($this->inCompany)(fn () => Contact::create(['display_name' => 'Ada', 'is_customer' => true])->id);
    $a = $sale('WC-1', ['contact_id' => $customer]);
    $b = $sale('WC-2', ['receipt_date' => '2026-06-20']);
    $c = $sale('WC-3', ['memo' => 'phone']);
    $sale('WC-4', ['reference' => 'batch-8', 'contact_id' => $customer]);

    $ids = fn (string $query): array => ($this->names)("/api/v1/sales-receipts?reference=batch-7&{$query}", 'id');

    expect($ids('sort=sales_receipt_no&direction=desc'))->toBe([$c, $b, $a])
        ->and($ids('sales_receipt_no=WC-2'))->toBe([$b])
        ->and($ids('sales_receipt_no=WC-4'))->toBe([])
        ->and($ids("contact_id={$customer}"))->toBe([$a])
        ->and($ids('status=posted'))->toBe([])
        ->and($ids('status=draft&to=2026-05-31&search=phone'))->toBe([$c]);

    $page = $this->getJson('/api/v1/sales-receipts?reference=batch-7&sort=id&direction=asc&per_page=2', $this->h)->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.*.id', [$a, $b]);
    expect($page->json('links.next'))->toContain('reference=batch-7');
});

it('keeps a reference filter on every page of an updated_since feed', function () {
    Carbon::setTestNow('2026-04-01 10:00:00');
    ($this->draft)('sales-receipts', ['sales_receipt_no' => 'WC-0', 'reference' => 'batch-7']);
    Carbon::setTestNow('2026-05-01 10:00:00');
    $ids = array_map(fn (int $n): int => ($this->draft)('sales-receipts', ['sales_receipt_no' => "WC-{$n}", 'reference' => $n === 2 ? 'batch-8' : 'batch-7']), [1, 2, 3, 4]);

    $feed = '/api/v1/sales-receipts?updated_since=2026-05-01T00:00:00Z&reference=batch-7&per_page=2';
    $first = $this->getJson($feed, $this->h)->assertOk()->assertJsonPath('data.*.id', [$ids[0], $ids[2]]);
    expect($first->json('meta.next_cursor'))->toBeString();

    $this->getJson("{$feed}&cursor=".$first->json('meta.next_cursor'), $this->h)->assertOk()
        ->assertJsonPath('data.*.id', [$ids[3]])
        ->assertJsonPath('meta.next_cursor', null);
});

// ---- list records with is_active ----------------------------------------------

it('filters the other list records by whether they are active', function (string $resource, string $model, Closure $attributes) {
    $inactive = ($this->inCompany)(fn () => $model::create(['is_active' => false] + $attributes($this)));
    $active = ($this->inCompany)(fn () => $model::query()->where('is_active', true)->count());

    $this->getJson("/api/v1/{$resource}?is_active=false", $this->h)->assertOk()->assertJsonPath('data.*.id', [$inactive->id]);
    $this->getJson("/api/v1/{$resource}?is_active=true&per_page=100", $this->h)->assertOk()
        ->assertJsonPath('meta.total', $active)
        ->assertJsonMissing(['id' => $inactive->id, 'name' => $inactive->name]);

    $this->getJson("/api/v1/{$resource}?is_active=yes", $this->h)->assertStatus(422)->assertJsonValidationErrors(['is_active']);
})->with([
    'tax codes' => ['tax-codes', TaxCode::class, fn (object $t) => ['code' => 'OLD', 'name' => 'Retired tax', 'rate_basis_points' => 0]],
    'tax agencies' => ['tax-agencies', TaxAgency::class, fn (object $t) => [
        'name' => 'Retired agency',
        'payable_account_id' => Account::query()->where('subtype', AccountSubtype::TaxPayable->value)->value('id'),
    ]],
    'payment terms' => ['payment-terms', PaymentTerm::class, fn (object $t) => ['name' => 'Net 90 (retired)', 'days' => 90]],
    'payment methods' => ['payment-methods', PaymentMethod::class, fn (object $t) => ['name' => 'Barter']],
    'asset categories' => ['asset-categories', AssetCategory::class, fn (object $t) => ['name' => 'Retired category']],
    'assets' => ['assets', Asset::class, fn (object $t) => Asset::factory()->make(['name' => 'Scrapped van'])->getAttributes()],
]);

// ---- updated_since ------------------------------------------------------------

it('keeps a filter on every page of an updated_since feed', function () {
    Carbon::setTestNow('2026-05-01 10:00:00');
    ($this->inCompany)(function () {
        foreach (['A', 'B', 'C'] as $name) {
            Contact::create(['display_name' => "Active {$name}", 'is_customer' => true]);
        }
        Contact::create(['display_name' => 'Inactive', 'is_customer' => true, 'is_active' => false]);
        Contact::create(['display_name' => 'Numbered', 'is_customer' => true, 'account_no' => 'WC-1']);
    });

    // An older change the feed's start leaves out.
    Carbon::setTestNow('2026-04-01 10:00:00');
    ($this->inCompany)(fn () => Contact::create(['display_name' => 'Earlier', 'is_customer' => true]));
    Carbon::setTestNow('2026-05-02 10:00:00');

    $first = $this->getJson('/api/v1/customers?updated_since=2026-05-01T00:00:00Z&is_active=true&per_page=2', $this->h)->assertOk();
    expect($first->json('data.*.display_name'))->toBe(['Active A', 'Active B'])
        ->and($first->json('meta.next_cursor'))->toBeString();

    $second = $this->getJson('/api/v1/customers?updated_since=2026-05-01T00:00:00Z&is_active=true&per_page=2&cursor='.$first->json('meta.next_cursor'), $this->h)->assertOk();
    expect($second->json('data.*.display_name'))->toBe(['Active C', 'Numbered'])
        ->and($second->json('meta.next_cursor'))->toBeNull();

    expect(($this->names)('/api/v1/customers?updated_since=2026-05-01T00:00:00Z&account_no=WC-1'))->toBe(['Numbered'])
        ->and(($this->names)('/api/v1/customers?updated_since=2026-05-01T00:00:00Z&is_active=false'))->toBe(['Inactive']);

    // A bad filter is refused on a sync feed as on a plain list.
    $this->getJson('/api/v1/customers?updated_since=2026-05-01T00:00:00Z&is_active=maybe', $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['is_active']);
});

// ---- refusals -----------------------------------------------------------------

it('answers 422 validation-failed, naming the parameter, for a value a filter can\'t use', function (string $uri, string $parameter, string $message) {
    $this->getJson("/api/v1/{$uri}", $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type) => str_ends_with($type, '/validation-failed'))
        ->assertJsonPath('detail', $message)
        ->assertJsonPath("errors.{$parameter}.0", $message)
        ->assertJsonCount(1, 'errors');
})->with([
    'an unknown account type' => ['accounts?type=revenue', 'type', 'The type filter must be one of: asset, liability, equity, income, expense. Separate several with commas.'],
    'one unknown type in a list' => ['accounts?type=income,revenue', 'type', 'The type filter must be one of: asset, liability, equity, income, expense. Separate several with commas.'],
    'a trailing comma' => ['accounts?type=income,', 'type', 'The type filter must be one of: asset, liability, equity, income, expense. Separate several with commas.'],
    'an empty type' => ['accounts?type=', 'type', 'The type filter must be one of: asset, liability, equity, income, expense. Separate several with commas.'],
    'a type sent as an array' => ['accounts?type[]=income', 'type', 'The type filter must be one of: asset, liability, equity, income, expense. Separate several with commas.'],
    'an unknown item type' => ['items?type=widget', 'type', 'The type filter must be one of: service, non_inventory, other_charge, inventory, bundle, subtotal, discount, payment. Separate several with commas.'],
    'is_active that is neither' => ['customers?is_active=maybe', 'is_active', 'The is_active filter must be true or false.'],
    'an empty is_active' => ['items?is_active=', 'is_active', 'The is_active filter must be true or false.'],
    'an empty email' => ['customers?email=', 'email', 'The email filter needs a value to match. Leave it out to list everything.'],
    'an empty account number' => ['vendors?account_no=', 'account_no', 'The account_no filter needs a value to match. Leave it out to list everything.'],
    'an account number sent as an array' => ['customers?account_no[]=1', 'account_no', 'The account_no filter takes a single value.'],
    'an empty SKU' => ['items?sku=', 'sku', 'The sku filter needs a value to match. Leave it out to list everything.'],
    'an empty invoice number' => ['invoices?invoice_no=', 'invoice_no', 'The invoice_no filter needs a value to match. Leave it out to list everything.'],
    'a blank reference' => ['receipts?reference=%20', 'reference', 'The reference filter needs a value to match. Leave it out to list everything.'],
    'a contact id that is not a number' => ['invoices?contact_id=acme', 'contact_id', 'The contact_id filter must be a record id: a whole number above zero.'],
]);

it('names every subtype when the subtype filter is refused', function () {
    $message = $this->getJson('/api/v1/accounts?subtype=chequing', $this->h)->assertStatus(422)->json('errors.subtype.0');

    foreach (AccountSubtype::cases() as $subtype) {
        expect($message)->toContain($subtype->value);
    }
});

it('leaves the older parameters as lenient as they were', function () {
    ($this->inCompany)(fn () => Contact::create(['display_name' => 'Ada', 'is_customer' => true]));
    $this->postJson('/api/v1/invoices', [
        'post' => false, 'contact_id' => ($this->inCompany)(fn () => Contact::query()->value('id')), 'invoice_date' => '2026-05-20',
        'lines' => [['description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated();

    // The spec's enums don't list these values, which is the point of the test.
    skipOpenApiValidation('unknown status, sort and bill_type values are sent on purpose');

    // An unknown status still matches nothing, and an unknown sort is still ignored.
    $this->getJson('/api/v1/invoices?status=nonsense', $this->h)->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/invoices?sort=nonsense', $this->h)->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/bills?bill_type=nonsense', $this->h)->assertOk()->assertJsonPath('meta.total', 0);
    // A parameter no list declares is ignored, as before.
    $this->getJson('/api/v1/invoices?colour=blue', $this->h)->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/journal-entries?contact_id=abc', $this->h)->assertOk();

    // Any direction but asc is desc, and a page size is clamped, not refused.
    $this->getJson('/api/v1/invoices?sort=id&direction=sideways', $this->h)->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/invoices?per_page=abc', $this->h)->assertOk()->assertJsonPath('meta.per_page', 1);
    $this->getJson('/api/v1/invoices?per_page=500', $this->h)->assertOk()->assertJsonPath('meta.per_page', 100);
    // Whatever read as a date still does.
    $this->getJson('/api/v1/invoices?from=2026-05-20T00:00:00Z&to=May+20+2026', $this->h)->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/invoices?from=2026-05-21', $this->h)->assertOk()->assertJsonPath('meta.total', 0);
    // An empty value is no value.
    $this->getJson('/api/v1/invoices?status=&sort=&from=&to=&search=', $this->h)->assertOk()->assertJsonPath('meta.total', 1);
});

it('answers 422, not 500, when a parameter that takes one value is sent as an array', function (string $uri, string $parameter) {
    $this->getJson("/api/v1/{$uri}", $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type) => str_ends_with($type, '/validation-failed'))
        ->assertJsonPath("errors.{$parameter}.0", "The {$parameter} parameter takes a single value.")
        ->assertJsonCount(1, 'errors');
})->with([
    'status' => ['invoices?status[]=posted', 'status'],
    'a nested status' => ['invoices?status[a][b]=posted', 'status'],
    'search' => ['customers?search[]=acme', 'search'],
    'sort' => ['invoices?sort[]=id', 'sort'],
    'direction' => ['invoices?direction[]=asc', 'direction'],
    'direction with a sort' => ['invoices?sort=id&direction[]=asc', 'direction'],
    'from' => ['invoices?from[]=2026-01-01', 'from'],
    'to' => ['bills?to[]=2026-01-01', 'to'],
    'per_page' => ['accounts?per_page[]=5', 'per_page'],
    'updated_since' => ['items?updated_since[]=2026-01-01', 'updated_since'],
    // Read as text outside the shared list parameters: the bills list's own
    // filter, and the deletions feed's start.
    'bill_type on bills' => ['bills?bill_type[]=vendor', 'bill_type'],
    'a nested bill_type' => ['bills?bill_type[a][b]=vendor', 'bill_type'],
    'since on the deletions feed' => ['deletions?since[]=2026-01-01', 'since'],
    'a nested since' => ['deletions?since[a][b]=2026-01-01T00:00:00Z', 'since'],
]);

it('answers 422, not 500, for a from or to that isn\'t a date', function (string $uri, string $parameter) {
    $this->getJson("/api/v1/{$uri}", $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type) => str_ends_with($type, '/validation-failed'))
        ->assertJsonPath("errors.{$parameter}.0", "The {$parameter} parameter must be a date, such as 2026-05-20.")
        ->assertJsonCount(1, 'errors');
})->with([
    'from' => ['invoices?from=soon', 'from'],
    'to' => ['invoices?to=2026-13-45', 'to'],
    'from on another list' => ['bills?from=notadate&to=2026-05-20', 'from'],
]);

it('applies a filter only on the lists that declare it', function () {
    // Contacts have no `type` filter and accounts no `email`: each is ignored there.
    $all = ($this->inCompany)(fn () => Account::query()->count());

    $this->getJson('/api/v1/accounts?email=nobody@example.com', $this->h)->assertOk()->assertJsonPath('meta.total', $all);
    $this->getJson('/api/v1/customers?type=', $this->h)->assertOk();

    expect(ListConfig::filters('bank-reconciliations'))->toBe([])
        ->and(ListConfig::filters('contacts')['email']['kind'])->toBe(ListFilter::Text);
});

// ---- access ---------------------------------------------------------------------

it('still refuses a key without the scope, or whose creator can\'t see customers, whatever the filter', function () {
    ($this->inCompany)(fn () => Contact::create(['display_name' => 'Ada', 'is_customer' => true, 'account_no' => 'WC-1042']));

    ['plaintext' => $purchasesOnly] = CompanyApiKey::mint($this->company, 'Purchases', null, ['purchases:read']);
    $this->getJson('/api/v1/customers?account_no=WC-1042', ['Authorization' => "Bearer {$purchasesOnly}"])
        ->assertForbidden()
        ->assertJsonMissing(['display_name' => 'Ada']);

    $payroll = predefinedRoleMember($this->company, PredefinedRole::PayrollProcessor);
    ['plaintext' => $byPayroll] = CompanyApiKey::mint($this->company, 'Payroll clerk', $payroll->id);
    $this->getJson('/api/v1/customers?account_no=WC-1042', ['Authorization' => "Bearer {$byPayroll}"])
        ->assertForbidden()
        ->assertJsonMissing(['display_name' => 'Ada']);

    // And never another organization's records. (Unbind first: the last
    // request left its organization bound, and a key is made in the bound one.)
    app()->forgetInstance('current_company');
    $other = Company::factory()->create();
    ['plaintext' => $otherKey] = CompanyApiKey::mint($other, 'Other');
    $this->getJson('/api/v1/customers?account_no=WC-1042', ['Authorization' => "Bearer {$otherKey}"])
        ->assertOk()
        ->assertJsonPath('meta.total', 0);
});

// ---- paging parameters ---------------------------------------------------------

it('refuses a page or cursor no list could have given', function (string $uri, string $parameter) {
    $this->getJson("/api/v1/{$uri}", $this->h)->assertStatus(422)->assertJsonValidationErrors([$parameter]);
})->with([
    'a page past any offset' => ['invoices?page=9223372036854775807', 'page'],
    'a page longer than an integer' => ['customers?page=99999999999999999999999', 'page'],
    'a page past any offset, invoice lines' => ['invoice-lines?page=9223372036854775807&per_page=200', 'page'],
    'several pages' => ['bills?page[]=1', 'page'],
    'several pages, invoice lines' => ['invoice-lines?page[]=1', 'page'],
    'text as a cursor' => ['invoices?updated_since=2020-01-01&cursor=garbage', 'cursor'],
    'several cursors' => ['invoices?updated_since=2020-01-01&cursor[]=1', 'cursor'],
    'a cursor without its columns' => ['invoices?updated_since=2020-01-01&cursor='.base64_encode('{"x":1,"_pointsToNextItems":true}'), 'cursor'],
    'a cursor with lists for values' => ['deletions?cursor='.base64_encode('{"deleted_at":["a"],"id":{"b":1},"_pointsToNextItems":true}'), 'cursor'],
    'a cursor whose time is not one' => ['deletions?cursor='.base64_encode('{"deleted_at":"soon","id":1,"_pointsToNextItems":true}'), 'cursor'],
    'several cursors, deletions' => ['deletions?cursor[]=1', 'cursor'],
    'several customers' => ['invoice-lines?customer[]=x', 'customer'],
    'several items' => ['invoice-lines?item[]=x', 'item'],
    'several descriptions' => ['invoice-lines?description[]=x', 'description'],
    'several accounts' => ['invoice-lines?account[]=x', 'account'],
    'several statuses' => ['invoice-lines?status[]=posted', 'status'],
    'several reconciled accounts' => ['bank-reconciliations?account_id[]=1', 'account_id'],
    'several dates on a report' => ['reports/ar-aging?as_of[]=2026-01-01', 'as_of'],
]);

it('refuses an oversized page on the general ledger report', function () {
    $account = ($this->inCompany)(fn () => Account::query()->value('id'));

    $this->getJson("/api/v1/reports/general-ledger?account_id={$account}&page=9223372036854775807", $this->h)
        ->assertStatus(422)->assertJsonValidationErrors(['page']);
});

it('answers every list with 422 for an oversized page and an altered cursor', function () {
    $lists = array_values(array_filter(
        array_keys(ApiRoutePermissionMap::RESOURCES),
        fn (string $resource): bool => Route::has("api.v1.{$resource}.index"),
    ));
    expect(count($lists))->toBeGreaterThan(20);

    foreach ($lists as $list) {
        expect($this->getJson("/api/v1/{$list}?page=9223372036854775807", $this->h)->status())->toBe(422, $list)
            ->and($this->getJson("/api/v1/{$list}?updated_since=2020-01-01&cursor=garbage", $this->h)->status())->toBe(422, $list);
    }
});

it('still reads a page past the last as empty', function () {
    $this->getJson('/api/v1/invoices?page=9999999999999999', $this->h)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/invoice-lines?page=9999999999999999&per_page=200', $this->h)->assertOk()->assertJsonCount(0, 'data');
});
