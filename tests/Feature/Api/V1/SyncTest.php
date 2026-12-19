<?php

use App\Actions\Banking\RecordStatementLine;
use App\Actions\Contacts\MergeContacts;
use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Enums\AccountSubtype;
use App\Http\Middleware\RejectEditLockedRecords;
use App\Models\Account;
use App\Models\ApiTombstone;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Support\Access\ApiRoutePermissionMap;
use App\Support\Api\ApiTombstones;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Support\Carbon;
use Tests\Support\Api\WatchApiWriteLocks;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function syncInvoiceBody(object $test, array $extra = [], string $description = 'Consulting', int $cents = 5000): array
{
    return [
        'contact_id' => $test->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['description' => $description, 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $test->income->id]],
    ] + $extra;
}

function syncDraftInvoice(object $test, string $description = 'Consulting'): array
{
    return test()->postJson('/api/v1/invoices', syncInvoiceBody($test, ['post' => false], $description), $test->h)->assertCreated()->json('data');
}

// ---- row_version and ETag --------------------------------------------------

it('serves row_version, created_at and updated_at, and the version as the ETag', function () {
    $created = $this->postJson('/api/v1/invoices', syncInvoiceBody($this, ['post' => false]), $this->h)->assertCreated();
    $version = $created->json('data.row_version');

    expect($version)->toBeInt()->toBeGreaterThanOrEqual(1)
        ->and($created->headers->get('ETag'))->toBe("\"{$version}\"")
        ->and($created->json('data.created_at'))->toEndWith('+00:00')
        ->and($created->json('data.updated_at'))->toEndWith('+00:00');

    $this->getJson("/api/v1/invoices/{$created->json('data.id')}", $this->h)->assertOk()->assertHeader('ETag', "\"{$version}\"");
    $this->getJson('/api/v1/invoices', $this->h)->assertOk()->assertHeaderMissing('ETag');
});

it('moves row_version when only a line changes, on post and on void', function () {
    $invoice = syncDraftInvoice($this);

    $patched = $this->patchJson("/api/v1/invoices/{$invoice['id']}", syncInvoiceBody($this, description: 'Consulting, May'), $this->h)->assertOk();
    expect($patched->json('data.row_version'))->toBeGreaterThan($invoice['row_version']);

    $posted = $this->postJson("/api/v1/invoices/{$invoice['id']}/post", [], $this->h)->assertOk();
    expect($posted->json('data.row_version'))->toBeGreaterThan($patched->json('data.row_version'));

    $voided = $this->postJson("/api/v1/invoices/{$invoice['id']}/void", [], $this->h)->assertOk();
    expect($voided->json('data.row_version'))->toBeGreaterThan($posted->json('data.row_version'));
});

it('moves an invoice\'s version and updated_at when a payment is applied to it', function () {
    $invoice = $this->postJson('/api/v1/invoices', syncInvoiceBody($this), $this->h)->assertCreated()->json('data');

    Carbon::setTestNow(now()->addMinutes(5));
    $this->postJson('/api/v1/receipts', [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-21',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => $invoice['total_cents'],
        'applications' => [['invoice_id' => $invoice['id'], 'amount_cents' => $invoice['total_cents']]],
    ], $this->h)->assertCreated();

    $after = $this->getJson("/api/v1/invoices/{$invoice['id']}", $this->h)->assertOk()->json('data');

    expect($after['status'])->toBe('paid')
        ->and($after['row_version'])->toBeGreaterThan($invoice['row_version'])
        ->and(Carbon::parse($after['updated_at'])->gt(Carbon::parse($invoice['updated_at'])))->toBeTrue();
});

it('doesn\'t move an account\'s version when only its cached balance changes', function () {
    app()->instance('current_company', $this->company);
    $before = $this->bank->fresh()->row_version;
    $this->bank->forceFill(['balance_cents' => 12345])->save();
    expect($this->bank->fresh()->row_version)->toBe($before);

    $this->bank->forceFill(['name' => 'Main chequing'])->save();
    expect($this->bank->row_version)->toBe($before + 1)
        ->and($this->bank->fresh()->row_version)->toBe($before + 1);
});

it('keeps row_version out of the audit trail', function () {
    app()->instance('current_company', $this->company);
    $this->bank->forceFill(['name' => 'Main chequing'])->save();

    $payload = DB::table('accounting_audit_logs')->where('auditable_type', Account::class)->where('auditable_id', $this->bank->id)->orderByDesc('id')->value('payload');

    expect($payload)->toContain('Main chequing')->not->toContain('row_version');
});

it('gives every model the API serves a row_version and deletion tombstones', function () {
    $models = array_keys(ApiTombstones::MODELS);

    foreach ($models as $model) {
        $traits = class_uses_recursive($model);
        expect($traits)->toHaveKey(HasRowVersion::class, message: "{$model} lacks HasRowVersion")
            ->and($traits)->toHaveKey(RecordsApiTombstones::class, message: "{$model} lacks RecordsApiTombstones");
    }

    $mapped = collect(ApiTombstones::MODELS)->pluck(0)->filter()->push('customers', 'vendors', 'employees')->sort()->values()->all();
    expect($mapped)->toBe(collect(array_keys(ApiRoutePermissionMap::RESOURCES))->sort()->values()->all());
});

it('bumps the version wherever a Save action rewrites an API record\'s child rows', function () {
    // Child rows are rewritten with builder deletes that fire no events on the
    // parent, so the action itself must move the version.
    $missing = [];

    foreach (glob(app_path('Actions/*/Save*.php')) as $file) {
        $source = (string) file_get_contents($file);

        if (preg_match_all('/(\$\w+)->(lines|applications|adjustments|components)\(\)->delete\(\);/', $source, $matches, PREG_SET_ORDER) === 0) {
            continue;
        }

        foreach ($matches as [$statement, $variable]) {
            if (! str_contains($source, "{$variable}->bumpRowVersion()") && servesApiModel($source)) {
                $missing[] = basename($file).': '.$statement;
            }
        }
    }

    expect($missing)->toBe([]);
});

/**
 * Whether an action's source saves one of the models the API serves.
 */
function servesApiModel(string $source): bool
{
    preg_match('/function handle\([^)]*?\??(\w+) \$\w+ = null/', $source, $match);

    return isset($match[1]) && isset(ApiTombstones::MODELS['App\\Models\\'.$match[1]]);
}

// ---- If-Match ----------------------------------------------------------------

it('runs a write whose If-Match names the current version, and refuses a stale one with 412', function () {
    $invoice = syncDraftInvoice($this);
    $read = "\"{$invoice['row_version']}\"";

    $first = $this->patchJson("/api/v1/invoices/{$invoice['id']}", syncInvoiceBody($this, description: 'First'), $this->h + ['If-Match' => $read])->assertOk();
    $now = "\"{$first->json('data.row_version')}\"";
    expect($first->headers->get('ETag'))->toBe($now)->not->toBe($read);

    $stale = $this->patchJson("/api/v1/invoices/{$invoice['id']}", syncInvoiceBody($this, description: 'Second'), $this->h + ['If-Match' => $read]);

    $stale->assertStatus(412)
        ->assertHeader('ETag', $now)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::PreconditionFailed));
    expect($this->getJson("/api/v1/invoices/{$invoice['id']}", $this->h)->json('data.lines.0.description'))->toBe('First');
});

it('matches If-Match against any listed tag or *, and never a weak tag', function (string $header, int $status) {
    $invoice = syncDraftInvoice($this);
    $header = str_replace('V', (string) $invoice['row_version'], $header);

    $this->patchJson("/api/v1/invoices/{$invoice['id']}", syncInvoiceBody($this, description: 'Changed'), $this->h + ['If-Match' => $header])
        ->assertStatus($status);
})->with([
    'list' => ['"999", "V"', 200],
    'star' => ['*', 200],
    'weak' => ['W/"V"', 412],
    'garbage' => ['V', 412],
]);

it('checks If-Match on deletes and actions too', function () {
    $invoice = syncDraftInvoice($this);
    $this->patchJson("/api/v1/invoices/{$invoice['id']}", syncInvoiceBody($this, description: 'Moved on'), $this->h)->assertOk();

    $read = "\"{$invoice['row_version']}\"";

    $this->postJson("/api/v1/invoices/{$invoice['id']}/post", [], $this->h + ['If-Match' => $read])->assertStatus(412);
    $this->deleteJson("/api/v1/invoices/{$invoice['id']}", [], $this->h + ['If-Match' => $read])->assertStatus(412);

    expect(Invoice::query()->withoutGlobalScopes()->find($invoice['id']))->not->toBeNull();
});

it('checks If-Match again inside the write, catching a change that lands after the first check', function () {
    $invoice = syncDraftInvoice($this);

    // Something else changes the invoice between CheckIfMatch and the write.
    app()->bind(RejectEditLockedRecords::class, fn () => new class
    {
        public function handle($request, Closure $next)
        {
            WatchApiWriteLocks::asSomeoneElse(fn () => Invoice::query()->withoutGlobalScopes()->findOrFail($request->route('invoice')->id)->bumpRowVersion());

            return $next($request);
        }
    });

    $this->postJson("/api/v1/invoices/{$invoice['id']}/post", [], $this->h + ['If-Match' => "\"{$invoice['row_version']}\""])
        ->assertStatus(412)
        ->assertHeader('ETag', '"'.($invoice['row_version'] + 1).'"');

    expect(Invoice::query()->withoutGlobalScopes()->find($invoice['id'])->journal_entry_id)->toBeNull();
});

// ---- updated_since -------------------------------------------------------------

it('lists only what changed since, oldest change first, paged by cursor', function () {
    Carbon::setTestNow('2026-05-20 09:00:00');
    $old = syncDraftInvoice($this, 'Old');
    Carbon::setTestNow('2026-05-20 10:00:00');
    $a = syncDraftInvoice($this, 'A');
    Carbon::setTestNow('2026-05-20 11:00:00');
    $b = syncDraftInvoice($this, 'B');
    Carbon::setTestNow('2026-05-20 12:00:00');
    $this->patchJson("/api/v1/invoices/{$old['id']}", syncInvoiceBody($this, description: 'Old, edited'), $this->h)->assertOk();

    $first = $this->getJson('/api/v1/invoices?updated_since=2026-05-20T10:00:00Z&per_page=2&sort=invoice_no', $this->h)->assertOk();

    expect(array_column($first->json('data'), 'id'))->toBe([$a['id'], $b['id']])
        ->and($first->json('meta.next_cursor'))->toBeString()
        ->and($first->json('meta'))->not->toHaveKey('total');

    $second = $this->getJson('/api/v1/invoices?updated_since=2026-05-20T10:00:00Z&per_page=2&cursor='.$first->json('meta.next_cursor'), $this->h)->assertOk();

    expect(array_column($second->json('data'), 'id'))->toBe([$old['id']])
        ->and($second->json('meta.next_cursor'))->toBeNull();
});

it('reads an updated_since offset, and refuses one that isn\'t ISO 8601', function () {
    Carbon::setTestNow('2026-05-20 10:00:00');
    $invoice = syncDraftInvoice($this);

    expect($this->getJson('/api/v1/invoices?updated_since=2026-05-20T11:00:00%2B02:00', $this->h)->json('data.0.id'))->toBe($invoice['id']);
    expect($this->getJson('/api/v1/invoices?updated_since=2026-05-20T10:00:01Z', $this->h)->json('data'))->toBe([]);

    $this->getJson('/api/v1/invoices?updated_since=yesterday', $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::ValidationFailed))
        ->assertJsonStructure(['errors' => ['updated_since']]);
});

// ---- contacts in the sync feed ---------------------------------------------------

it('doesn\'t count an invoice, payment or bill as a change to the contact', function () {
    app()->instance('current_company', $this->company);
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first();
    $this->customer->update(['is_vendor' => true]);
    $before = $this->customer->fresh();
    app()->forgetInstance('current_company');

    $this->travel(1)->hours();
    $since = now()->utc()->format('Y-m-d\TH:i:s\Z');

    $invoice = $this->postJson('/api/v1/invoices', syncInvoiceBody($this), $this->h)->assertCreated()->json('data');
    expect($this->customer->fresh()->ar_balance_cents)->toBe($invoice['total_cents']);

    $this->postJson('/api/v1/receipts', [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-21',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => 1000,
        'applications' => [['invoice_id' => $invoice['id'], 'amount_cents' => 1000]],
    ], $this->h)->assertCreated();
    $this->postJson('/api/v1/bills', [
        'contact_id' => $this->customer->id,
        'bill_date' => '2026-05-20',
        'lines' => [['description' => 'Supplies', 'quantity' => '1', 'unit_price_cents' => 2500, 'account_id' => $expense->id]],
    ], $this->h)->assertCreated();

    $after = $this->customer->fresh();
    expect($after->ar_balance_cents)->toBe($invoice['total_cents'] - 1000)
        ->and($after->ap_balance_cents)->toBe(2500)
        ->and($after->row_version)->toBe($before->row_version)
        ->and($after->updated_at->equalTo($before->updated_at))->toBeTrue();

    $this->getJson("/api/v1/customers?updated_since={$since}", $this->h)->assertOk()->assertJsonPath('data', []);
    $this->getJson("/api/v1/vendors?updated_since={$since}", $this->h)->assertOk()->assertJsonPath('data', []);
});

it('lists a customer whose details changed, and not one saved with the same values', function () {
    $body = ['display_name' => 'Acme', 'email' => 'billing@acme.example'];
    $saved = $this->patchJson("/api/v1/customers/{$this->customer->id}", $body, $this->h)->assertOk()->json('data');

    $this->travel(1)->hours();
    $since = now()->utc()->format('Y-m-d\TH:i:s\Z');

    $same = $this->patchJson("/api/v1/customers/{$this->customer->id}", $body, $this->h)->assertOk()->json('data');
    expect($same['row_version'])->toBe($saved['row_version'])->and($same['updated_at'])->toBe($saved['updated_at']);
    $this->getJson("/api/v1/customers?updated_since={$since}", $this->h)->assertOk()->assertJsonPath('data', []);

    $this->patchJson("/api/v1/customers/{$this->customer->id}", ['phone' => '604-555-0100'] + $body, $this->h)->assertOk();

    $feed = $this->getJson("/api/v1/customers?updated_since={$since}", $this->h)->assertOk()->json('data');
    expect(array_column($feed, 'id'))->toBe([$this->customer->id])
        ->and($feed[0]['phone'])->toBe('604-555-0100')
        ->and($feed[0]['is_active'])->toBeTrue()
        ->and($feed[0]['row_version'])->toBeGreaterThan($saved['row_version']);
});

it('lists a customer made inactive, with is_active false', function () {
    $this->travel(1)->hours();
    $since = now()->utc()->format('Y-m-d\TH:i:s\Z');

    app()->instance('current_company', $this->company);
    $this->customer->update(['is_active' => false]);
    app()->forgetInstance('current_company');

    $this->getJson("/api/v1/customers?updated_since={$since}", $this->h)
        ->assertOk()
        ->assertJsonPath('data.0.id', $this->customer->id)
        ->assertJsonPath('data.0.is_active', false);
});

it('returns is_active for every contact role', function (string $resource) {
    $this->postJson("/api/v1/{$resource}", ['display_name' => 'On'], $this->h)->assertCreated()->assertJsonPath('data.is_active', true);
    $this->postJson("/api/v1/{$resource}", ['display_name' => 'Off', 'is_active' => false], $this->h)->assertCreated()->assertJsonPath('data.is_active', false);
})->with(['customers', 'vendors', 'employees']);

it('moves the surviving contact\'s version when a merge changes it, and lists the other as deleted', function () {
    app()->instance('current_company', $this->company);
    $duplicate = Contact::create(['display_name' => 'Acme (dup)', 'is_customer' => true, 'is_vendor' => true, 'tax_number' => '123456789']);
    $before = $this->customer->fresh()->row_version;

    $survivor = app(MergeContacts::class)->handle($duplicate, $this->customer->fresh());
    app()->forgetInstance('current_company');

    expect($survivor->tax_number)->toBe('123456789')
        ->and($survivor->row_version)->toBeGreaterThan($before);

    $gone = collect($this->getJson('/api/v1/deletions', $this->h)->assertOk()->json('data'))->where('id', $duplicate->id);
    expect($gone->pluck('resource')->sort()->values()->all())->toBe(['customers', 'vendors']);
    $this->getJson("/api/v1/customers/{$duplicate->id}", $this->h)->assertNotFound();
});

it('moves a vendor\'s version when a statement line teaches it a default category', function () {
    app()->instance('current_company', $this->company);
    $this->actingAs($this->owner);
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first();
    $vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
    $import = BankStatementImport::factory()->create(['account_id' => $this->bank->id]);
    $line = fn (): BankStatementLine => BankStatementLine::factory()->create([
        'bank_statement_import_id' => $import->id,
        'account_id' => $this->bank->id,
        'txn_date' => '2026-06-10',
        'amount_cents' => -1000,
    ]);

    app(RecordStatementLine::class)->handle($line(), $expense->id, $vendor->id);
    $learned = $vendor->fresh();
    expect($learned->default_expense_account_id)->toBe($expense->id)
        ->and($learned->row_version)->toBeGreaterThan($vendor->row_version);

    // Nothing left to learn, so nothing moves.
    app(RecordStatementLine::class)->handle($line(), $expense->id, $vendor->id);
    expect($vendor->fresh()->row_version)->toBe($learned->row_version);
});

it('still lists an account whose balance moved, because the API serves that balance', function () {
    app()->instance('current_company', $this->company);
    $before = $this->income->fresh()->row_version;
    app()->forgetInstance('current_company');

    $this->travel(1)->hours();
    $since = now()->utc()->format('Y-m-d\TH:i:s\Z');
    $this->postJson('/api/v1/invoices', syncInvoiceBody($this), $this->h)->assertCreated();

    $account = collect($this->getJson("/api/v1/accounts?updated_since={$since}&per_page=100", $this->h)->assertOk()->json('data'))->firstWhere('id', $this->income->id);

    expect($account)->not->toBeNull()
        ->and($account['balance_cents'])->toBe(5000)
        ->and($account['row_version'])->toBe($before);
});

// ---- deletions -------------------------------------------------------------------

it('lists a deleted document, and the journal entry it posted', function () {
    Carbon::setTestNow('2026-05-20 10:00:00');
    $invoice = $this->postJson('/api/v1/invoices', syncInvoiceBody($this), $this->h)->assertCreated()->json('data');
    $entryId = Invoice::query()->withoutGlobalScopes()->find($invoice['id'])->journal_entry_id;

    Carbon::setTestNow('2026-05-21 09:30:00');
    $this->deleteJson("/api/v1/invoices/{$invoice['id']}?permanent=true", [], $this->h)->assertNoContent();

    $deletions = $this->getJson('/api/v1/deletions?since=2026-05-21', $this->h)->assertOk()->json('data');

    expect($deletions)->toContain(
        ['resource' => 'invoices', 'id' => $invoice['id'], 'document_number' => $invoice['invoice_no'], 'deleted_at' => '2026-05-21T09:30:00+00:00'],
    )->and(collect($deletions)->firstWhere('resource', 'journal-entries')['id'] ?? null)->toBe($entryId);

    expect($this->getJson('/api/v1/deletions?since=2026-05-22', $this->h)->json('data'))->toBe([]);
});

it('lists a deleted contact once for each role it had', function () {
    app()->instance('current_company', $this->company);
    $both = Contact::create(['display_name' => 'Both', 'is_customer' => true, 'is_vendor' => true]);
    $both->forceDelete();
    app()->forgetInstance('current_company');

    $rows = collect($this->getJson('/api/v1/deletions', $this->h)->json('data'))->where('id', $both->id);

    expect($rows->pluck('resource')->sort()->values()->all())->toBe(['customers', 'vendors']);
});

it('shows a key only the deletions it could read', function () {
    $invoice = syncDraftInvoice($this);
    $this->deleteJson("/api/v1/invoices/{$invoice['id']}", [], $this->h)->assertNoContent();
    ['plaintext' => $purchasesOnly] = CompanyApiKey::mint($this->company, 'Purchases', $this->owner->id, ['purchases:read']);

    expect($this->getJson('/api/v1/deletions', ['Authorization' => "Bearer {$purchasesOnly}"])->assertOk()->json('data'))->toBe([])
        ->and($this->getJson('/api/v1/deletions', $this->h)->json('data.0.resource'))->toBe('invoices');
});

it('takes the tombstone back when a soft-deleted record is restored', function () {
    app()->instance('current_company', $this->company);
    $contact = Contact::create(['display_name' => 'Comes back', 'is_customer' => true]);
    $contact->delete();
    expect(ApiTombstone::query()->where('resource_id', $contact->id)->count())->toBe(1);

    $contact->restore();
    expect(ApiTombstone::query()->where('resource_id', $contact->id)->count())->toBe(0);
});

it('pages deletions by cursor and validates since', function () {
    app()->instance('current_company', $this->company);
    foreach (range(1, 3) as $n) {
        Contact::create(['display_name' => "Gone {$n}", 'is_customer' => true])->forceDelete();
    }
    app()->forgetInstance('current_company');

    $first = $this->getJson('/api/v1/deletions?per_page=2', $this->h)->assertOk();
    $second = $this->getJson('/api/v1/deletions?per_page=2&cursor='.$first->json('meta.next_cursor'), $this->h)->assertOk();

    expect($first->json('data'))->toHaveCount(2)
        ->and($second->json('data'))->toHaveCount(1)
        ->and($second->json('meta.next_cursor'))->toBeNull();

    $this->getJson('/api/v1/deletions?since=last-week', $this->h)->assertStatus(422)->assertJsonStructure(['errors' => ['since']]);
});
