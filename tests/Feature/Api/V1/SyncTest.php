<?php

use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Enums\AccountSubtype;
use App\Http\Middleware\RejectEditLockedRecords;
use App\Models\Account;
use App\Models\ApiTombstone;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Support\Access\ApiRoutePermissionMap;
use App\Support\Api\ApiTombstones;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Support\Carbon;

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
            Invoice::query()->withoutGlobalScopes()->findOrFail($request->route('invoice')->id)->bumpRowVersion();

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
