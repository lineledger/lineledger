<?php

use App\Actions\Recurring\SaveRecurringDocument;
use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\PaymentTerm;
use App\Models\RolePermission;
use App\Models\TaxAgency;
use App\Models\TaxReturn;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Access\PermissionResolver;
use App\Services\Deletion\DeletionCleanup;
use App\Services\Webhooks\WebhookDeliveries;
use App\Services\Webhooks\WebhookEventRecorder;
use App\Support\Access\Grant;
use App\Support\Api\ApiTombstones;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| Webhook events
|--------------------------------------------------------------------------
| `<resource>.created`, `.updated` and `.deleted` for every record the REST API
| serves, whoever changed it. The delivery job is faked throughout, so these
| tests look at the deliveries that were queued and never send anything.
*/

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    fakeWebhookDns();

    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    app()->forgetInstance('current_company');

    $this->endpoint = makeWebhookEndpoint($this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * The events queued for delivery so far, as [type => payload data], oldest first.
 *
 * @return list<array{type: string, data: array<string, mixed>}>
 */
function queuedWebhookEvents(?int $endpointId = null): array
{
    return WebhookDelivery::query()->withoutGlobalScopes()
        ->when($endpointId !== null, fn ($query) => $query->where('webhook_endpoint_id', $endpointId))
        ->orderBy('id')
        ->get()
        ->map(fn (WebhookDelivery $delivery): array => ['type' => $delivery->event_type, 'data' => $delivery->payloadData()['data']])
        ->all();
}

function webhookInvoiceBody(object $test, array $extra = [], string $description = 'Consulting'): array
{
    return [
        'contact_id' => $test->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['description' => $description, 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $test->income->id]],
    ] + $extra;
}

// ---- which resources -------------------------------------------------------

it('offers an event for every resource the API serves, and none for the webhook tables', function () {
    $resources = WebhookEvents::resources();

    $served = collect(ApiTombstones::MODELS)->pluck(0)->filter()->push('customers', 'vendors', 'employees')
        ->reject(fn (string $resource) => $resource === 'webhook-endpoints')->sort()->values()->all();

    expect($resources)->toBe($served)
        ->and($resources)->toContain('invoices', 'sales-orders', 'customers', 'vendors', 'employees', 'journal-entries')
        ->and($resources)->not->toContain('webhook-endpoints')
        ->and(WebhookEvents::KINDS)->toBe(['created', 'updated', 'deleted'])
        ->and(WebhookEvents::isSubscribable('invoices.created'))->toBeTrue()
        ->and(WebhookEvents::isSubscribable('sales-orders.deleted'))->toBeTrue();
});

it('matches a subscription by everything, by resource or by one event', function () {
    expect(WebhookEvents::matches(['*'], 'bills.deleted'))->toBeTrue()
        ->and(WebhookEvents::matches(['invoices.*'], 'invoices.updated'))->toBeTrue()
        ->and(WebhookEvents::matches(['invoices.*'], 'bills.updated'))->toBeFalse()
        ->and(WebhookEvents::matches(['invoices.created'], 'invoices.created'))->toBeTrue()
        ->and(WebhookEvents::matches(['invoices.created'], 'invoices.updated'))->toBeFalse()
        ->and(WebhookEvents::matches([], 'invoices.updated'))->toBeFalse()
        ->and(WebhookEvents::matches([], 'ping'))->toBeTrue()
        ->and(WebhookEvents::isSubscribable('invoices.*'))->toBeTrue()
        ->and(WebhookEvents::isSubscribable('invoices.voided'))->toBeFalse()
        ->and(WebhookEvents::isSubscribable('webhook-endpoints.updated'))->toBeFalse()
        ->and(WebhookEvents::isSubscribable('ping'))->toBeFalse()
        ->and(WebhookEvents::normalise(['invoices.*', 'invoices.*', 'nonsense']))->toBe(['invoices.*'])
        ->and(WebhookEvents::normalise(['invoices.*', '*']))->toBe(['*'])
        ->and(WebhookEvents::normalise(null))->toBe(['*']);
});

// ---- who made the change ------------------------------------------------------

it('sends created, updated and deleted for a write made through the API', function () {
    $created = $this->postJson('/api/v1/invoices', webhookInvoiceBody($this, ['post' => false]), $this->h)->assertCreated()->json('data');

    $events = queuedWebhookEvents();
    $invoiceEvent = collect($events)->firstWhere('type', 'invoices.created');

    expect($invoiceEvent['data'])->toBe([
        'resource' => 'invoices',
        'id' => $created['id'],
        'row_version' => $created['row_version'],
        'document_number' => $created['invoice_no'],
        'url' => 'http://localhost/api/v1/invoices/'.$created['id'],
    ])->and(collect($events)->where('type', 'invoices.created'))->toHaveCount(1);

    // A change to its lines only (a builder rewrite the action reports with bumpRowVersion()).
    $patched = $this->patchJson("/api/v1/invoices/{$created['id']}", webhookInvoiceBody($this, description: 'Consulting, May'), $this->h)->assertOk()->json('data');

    $updated = collect(queuedWebhookEvents())->where('type', 'invoices.updated')->values();
    expect($updated)->toHaveCount(1)
        ->and($updated[0]['data']['row_version'])->toBe($patched['row_version'])
        ->and($updated[0]['data']['row_version'])->toBeGreaterThan($created['row_version']);

    $this->deleteJson("/api/v1/invoices/{$created['id']}", [], $this->h)->assertNoContent();

    $deleted = collect(queuedWebhookEvents())->where('type', 'invoices.deleted')->values();
    expect($deleted)->toHaveCount(1)
        ->and($deleted[0]['data'])->toMatchArray(['resource' => 'invoices', 'id' => $created['id'], 'document_number' => $created['invoice_no']])
        ->and($deleted[0]['data'])->not->toHaveKey('url');

    Queue::assertPushed(DeliverWebhook::class, WebhookDelivery::query()->withoutGlobalScopes()->count());
});

it('sends the journal entries a posted document takes with it when it is deleted for good', function () {
    $invoice = $this->postJson('/api/v1/invoices', webhookInvoiceBody($this), $this->h)->assertCreated()->json('data');
    $entryId = Invoice::query()->withoutGlobalScopes()->findOrFail($invoice['id'])->journal_entry_id;

    expect(collect(queuedWebhookEvents())->pluck('type'))->toContain('invoices.created', 'journal-entries.created');

    $this->deleteJson("/api/v1/invoices/{$invoice['id']}?permanent=true", [], $this->h)->assertNoContent();

    $deleted = collect(queuedWebhookEvents())->filter(fn (array $event) => str_ends_with($event['type'], '.deleted'))->keyBy('type');

    expect($deleted->keys()->sort()->values()->all())->toBe(['invoices.deleted', 'journal-entries.deleted'])
        ->and($deleted['journal-entries.deleted']['data']['id'])->toBe($entryId)
        ->and($deleted['journal-entries.deleted']['data'])->not->toHaveKey('url');
});

it('sends an event for a write made in the web app', function () {
    Livewire::actingAs($this->owner)
        ->test('pages::settings.lists.payment-terms', ['company' => $this->company])
        ->call('openCreate')
        ->set('f_name', 'Net 45')
        ->set('f_days', 45)
        ->call('save')
        ->assertHasNoErrors();

    $term = PaymentTerm::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'Net 45')->firstOrFail();

    expect(queuedWebhookEvents())->toBe([[
        'type' => 'payment-terms.created',
        'data' => [
            'resource' => 'payment-terms',
            'id' => $term->id,
            'row_version' => 1,
            'document_number' => null,
            'url' => 'http://localhost/api/v1/payment-terms/'.$term->id,
        ],
    ]]);
});

it('sends an event for a write made by a scheduled command, with no organization bound', function () {
    app()->instance('current_company', $this->company);
    app(SaveRecurringDocument::class)->handle([
        'document_type' => 'invoice',
        'contact_id' => $this->customer->id,
        'terms_id' => null,
        'memo' => 'Monthly retainer',
        'name' => 'Retainer',
        'frequency' => 'monthly',
        'start_date' => now()->subDay()->toDateString(),
        'day_of_month' => (int) now()->subDay()->format('j'),
        'end_type' => 'never',
        'lines' => [['item_id' => null, 'account_id' => $this->income->id, 'description' => 'Service', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => null]],
    ]);
    app()->forgetInstance('current_company');
    flushWebhookEvents();
    WebhookDelivery::query()->withoutGlobalScopes()->delete();

    $this->artisan('recurring:generate', ['--sync' => true])->assertSuccessful();

    // The process ends: whatever the command left is flushed.
    app()->terminate();

    $invoice = Invoice::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
    $event = collect(queuedWebhookEvents())->firstWhere('type', 'invoices.created');

    expect($event)->not->toBeNull()
        ->and($event['data']['id'])->toBe($invoice->id)
        ->and($event['data']['document_number'])->toBe($invoice->invoice_no)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->pluck('company_id')->unique()->all())->toBe([$this->company->id]);
});

it('uses the record\'s own organization, not whichever one is bound when the events are flushed', function () {
    $other = Company::factory()->create();
    $otherEndpoint = makeWebhookEndpoint($other);

    app()->instance('current_company', $this->company);
    $contact = Contact::create(['display_name' => 'Ours', 'is_customer' => true]);

    // A command that moved on to the next organization before it finished.
    app()->instance('current_company', $other);
    flushWebhookEvents();

    $delivery = WebhookDelivery::query()->withoutGlobalScopes()->sole();

    expect($delivery->company_id)->toBe($this->company->id)
        ->and($delivery->webhook_endpoint_id)->toBe($this->endpoint->id)
        ->and($delivery->payloadData()['data']['id'])->toBe($contact->id)
        ->and(queuedWebhookEvents($otherEndpoint->id))->toBe([]);
});

// ---- what counts as a change ------------------------------------------------

it('sends nothing when only a cached balance changes', function () {
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();

    $bank->forceFill(['balance_cents' => 12345])->save();
    flushWebhookEvents();

    expect(queuedWebhookEvents())->toBe([]);

    $bank->forceFill(['name' => 'Main chequing'])->save();
    flushWebhookEvents();

    expect(array_column(queuedWebhookEvents(), 'type'))->toBe(['accounts.updated']);
});

it('doesn\'t tell a customer\'s endpoint about an invoice posted to them', function () {
    $this->postJson('/api/v1/invoices', webhookInvoiceBody($this), $this->h)->assertCreated();

    expect(collect(queuedWebhookEvents())->pluck('type')->filter(fn (string $type) => str_starts_with($type, 'customers.'))->all())->toBe([]);
});

it('sends nothing for a save that changes nothing', function () {
    $body = ['display_name' => 'Acme'];

    $this->patchJson("/api/v1/customers/{$this->customer->id}", $body, $this->h)->assertOk();

    expect(queuedWebhookEvents())->toBe([]);
});

it('sends nothing about webhook endpoints themselves', function () {
    $created = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/second'], $this->h)->assertCreated()->json('data');
    $this->patchJson("/api/v1/webhook-endpoints/{$created['id']}", ['description' => 'Shop'], $this->h)->assertOk();
    $this->deleteJson("/api/v1/webhook-endpoints/{$created['id']}", [], $this->h)->assertNoContent();

    expect(queuedWebhookEvents())->toBe([]);
});

it('sends updated when a record\'s version is moved by a plain query, as taking deleted lines off a reconciliation or a draft tax return does', function () {
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $reconciliation = BankReconciliation::factory()->create(['account_id' => $bank->id, 'marked_line_ids' => [11, 12, 13]]);
    $return = TaxReturn::create([
        'tax_agency_id' => TaxAgency::query()->value('id'), 'tax_return_no' => 'TR-1', 'status' => 'draft',
        'period_start' => now()->subQuarter()->startOfQuarter()->toDateString(), 'period_end' => now()->subQuarter()->endOfQuarter()->toDateString(),
        'excluded_journal_line_ids' => [12, 40],
    ]);
    flushWebhookEvents();
    WebhookDelivery::query()->withoutGlobalScopes()->delete();

    $cleanup = app(DeletionCleanup::class);
    $cleanup->unmarkInProgressReconciliations($this->company->id, [12]);
    $cleanup->unexcludeFromDraftTaxReturns($this->company->id, [12]);
    flushWebhookEvents();

    $events = collect(queuedWebhookEvents())->keyBy('type');

    expect($events->keys()->sort()->values()->all())->toBe(['bank-reconciliations.updated', 'tax-returns.updated'])
        ->and($reconciliation->fresh()->row_version)->toBe(2)
        ->and($events['bank-reconciliations.updated']['data'])->toMatchArray(['id' => $reconciliation->id, 'row_version' => 2])
        ->and($events['tax-returns.updated']['data'])->toMatchArray(['id' => $return->id, 'row_version' => 2, 'document_number' => $return->tax_return_no]);

    // Lines that weren't on either: nothing moved, nothing sent.
    WebhookDelivery::query()->withoutGlobalScopes()->delete();
    $cleanup->unmarkInProgressReconciliations($this->company->id, [99]);
    $cleanup->unexcludeFromDraftTaxReturns($this->company->id, [99]);
    flushWebhookEvents();

    expect(queuedWebhookEvents())->toBe([]);
});

// ---- one event per record -------------------------------------------------------

it('sends one event for a record touched several times in one transaction: created beats updated', function () {
    app()->instance('current_company', $this->company);

    DB::transaction(function () {
        $contact = Contact::create(['display_name' => 'Busy', 'is_customer' => true]);
        $contact->update(['email' => 'busy@example.com']);
        $contact->update(['phone' => '604-555-0100']);
        $contact->bumpRowVersion();
    });
    flushWebhookEvents();

    $events = queuedWebhookEvents();
    $contact = Contact::query()->where('display_name', 'Busy')->firstOrFail();

    expect(array_column($events, 'type'))->toBe(['customers.created'])
        ->and($events[0]['data']['row_version'])->toBe($contact->row_version)
        ->and($contact->row_version)->toBeGreaterThan(1);
});

it('sends one event for a record changed in several transactions of one request', function () {
    app()->instance('current_company', $this->company);

    DB::transaction(fn () => $this->customer->update(['email' => 'a@example.com']));
    DB::transaction(fn () => $this->customer->update(['email' => 'b@example.com']));
    $this->customer->update(['phone' => '604-555-0100']);
    flushWebhookEvents();

    $events = queuedWebhookEvents();

    expect(array_column($events, 'type'))->toBe(['customers.updated'])
        ->and($events[0]['data']['row_version'])->toBe($this->customer->fresh()->row_version);
});

it('lets deleted beat created and updated', function () {
    app()->instance('current_company', $this->company);

    DB::transaction(function () {
        $term = PaymentTerm::create(['name' => 'Net 7', 'days' => 7]);
        $term->update(['days' => 8]);
        $term->delete();
    });
    $this->customer->update(['email' => 'gone@example.com']);
    $this->customer->forceDelete();
    flushWebhookEvents();

    expect(array_column(queuedWebhookEvents(), 'type'))->toEqualCanonicalizing(['payment-terms.deleted', 'customers.deleted']);
});

it('sends nothing for a transaction that rolls back', function () {
    app()->instance('current_company', $this->company);

    try {
        DB::transaction(function () {
            Contact::create(['display_name' => 'Never was', 'is_customer' => true]);
            $this->customer->update(['email' => 'rolled@back.example']);

            throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
        // rolled back
    }

    // A savepoint that rolls back inside a transaction that commits.
    DB::transaction(function () {
        PaymentTerm::create(['name' => 'Kept', 'days' => 10]);

        try {
            DB::transaction(function () {
                PaymentTerm::create(['name' => 'Dropped', 'days' => 11]);

                throw new RuntimeException('no');
            });
        } catch (RuntimeException) {
            // only the inner one
        }
    });
    flushWebhookEvents();

    $events = queuedWebhookEvents();
    $kept = PaymentTerm::query()->where('name', 'Kept')->firstOrFail();

    expect(array_column($events, 'type'))->toBe(['payment-terms.created'])
        ->and($events[0]['data']['id'])->toBe($kept->id)
        ->and(Contact::query()->where('display_name', 'Never was')->exists())->toBeFalse();
});

it('holds events until the transaction commits', function () {
    app()->instance('current_company', $this->company);

    DB::transaction(function () {
        Contact::create(['display_name' => 'Pending', 'is_customer' => true]);
        flushWebhookEvents();

        expect(queuedWebhookEvents())->toBe([]);
    });

    flushWebhookEvents();

    expect(array_column(queuedWebhookEvents(), 'type'))->toBe(['customers.created']);
});

it('doesn\'t write deliveries inside someone else\'s open transaction', function () {
    app()->instance('current_company', $this->company);
    $this->customer->update(['phone' => '604-555-0100']);

    // A job run in step inside a later transaction asks for a flush.
    DB::transaction(function () {
        WebhookEventRecorder::flushPending();

        expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and(app(WebhookEventRecorder::class)->pending())->toHaveCount(1);
    });

    WebhookEventRecorder::flushPending();

    expect(array_column(queuedWebhookEvents(), 'type'))->toBe(['customers.updated']);
});

// ---- contacts: one resource per role ----------------------------------------

it('sends a contact\'s events once for each role it has', function () {
    app()->instance('current_company', $this->company);

    $both = Contact::create(['display_name' => 'Both', 'is_customer' => true, 'is_vendor' => true]);
    flushWebhookEvents();

    $events = queuedWebhookEvents();

    expect(array_column($events, 'type'))->toEqualCanonicalizing(['customers.created', 'vendors.created'])
        ->and(collect($events)->firstWhere('type', 'vendors.created')['data']['url'])->toBe('http://localhost/api/v1/vendors/'.$both->id);
});

it('reports a role gained as created and a role lost as deleted for that resource', function () {
    app()->instance('current_company', $this->company);

    $this->customer->update(['is_vendor' => true]);
    flushWebhookEvents();

    expect(array_column(queuedWebhookEvents(), 'type'))->toEqualCanonicalizing(['customers.updated', 'vendors.created']);

    WebhookDelivery::query()->withoutGlobalScopes()->delete();
    $this->customer->update(['is_customer' => false, 'email' => 'vendor@example.com']);
    flushWebhookEvents();

    $events = collect(queuedWebhookEvents())->keyBy('type');

    expect($events->keys()->sort()->values()->all())->toBe(['customers.deleted', 'vendors.updated'])
        ->and($events['customers.deleted']['data'])->not->toHaveKey('url');
});

it('reports a restored record as updated, and as updated when it was deleted and restored in one go', function () {
    app()->instance('current_company', $this->company);

    $this->customer->delete();
    flushWebhookEvents();
    expect(array_column(queuedWebhookEvents(), 'type'))->toBe(['customers.deleted']);

    WebhookDelivery::query()->withoutGlobalScopes()->delete();
    $this->customer->restore();
    flushWebhookEvents();
    expect(array_column(queuedWebhookEvents(), 'type'))->toBe(['customers.updated'])
        ->and(queuedWebhookEvents()[0]['data'])->toHaveKey('url');

    WebhookDelivery::query()->withoutGlobalScopes()->delete();
    DB::transaction(function () {
        $this->customer->delete();
        $this->customer->restore();
    });
    flushWebhookEvents();
    expect(array_column(queuedWebhookEvents(), 'type'))->toBe(['customers.updated']);
});

it('reports a soft-deleted record deleted for good only once', function () {
    app()->instance('current_company', $this->company);

    $this->customer->delete();
    flushWebhookEvents();
    $this->customer->forceDelete();
    flushWebhookEvents();

    expect(array_column(queuedWebhookEvents(), 'type'))->toBe(['customers.deleted']);
});

// ---- who is told ------------------------------------------------------------------

it('sends an organization\'s events only to its own endpoints', function () {
    $other = Company::factory()->create();
    $otherEndpoint = makeWebhookEndpoint($other);

    app()->instance('current_company', $this->company);
    Contact::create(['display_name' => 'Ours', 'is_customer' => true]);
    app()->instance('current_company', $other);
    Contact::create(['display_name' => 'Theirs', 'is_vendor' => true]);
    flushWebhookEvents();

    expect(array_column(queuedWebhookEvents($this->endpoint->id), 'type'))->toBe(['customers.created'])
        ->and(array_column(queuedWebhookEvents($otherEndpoint->id), 'type'))->toBe(['vendors.created'])
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $otherEndpoint->id)->value('company_id'))->toBe($other->id);
});

it('sends each endpoint only what it subscribed to, with one event id across endpoints', function () {
    $invoicesOnly = makeWebhookEndpoint($this->company, ['events' => ['invoices.*'], 'url' => 'https://hooks.example.com/invoices']);
    $createdOnly = makeWebhookEndpoint($this->company, ['events' => ['customers.created'], 'url' => 'https://hooks.example.com/new-customers']);

    app()->instance('current_company', $this->company);
    $contact = Contact::create(['display_name' => 'New', 'is_customer' => true]);
    flushWebhookEvents();
    $contact->update(['email' => 'new@example.com']);
    flushWebhookEvents();

    expect(array_column(queuedWebhookEvents($this->endpoint->id), 'type'))->toBe(['customers.created', 'customers.updated'])
        ->and(queuedWebhookEvents($invoicesOnly->id))->toBe([])
        ->and(array_column(queuedWebhookEvents($createdOnly->id), 'type'))->toBe(['customers.created']);

    $ids = WebhookDelivery::query()->withoutGlobalScopes()->where('event_type', 'customers.created')->pluck('event_id');

    expect($ids)->toHaveCount(2)
        ->and($ids->unique())->toHaveCount(1)
        ->and($ids->first())->toStartWith('evt_');
});

// ---- what an endpoint may be told ---------------------------------------------------

it('sends an endpoint only events about resources whoever set it up may view', function () {
    $clerk = grantedMember($this->company, [
        Activity::ApiKeys->value => Grant::full(),
        Activity::Customers->value => Grant::partial(PermissionAction::View),
    ]);
    $theirs = makeWebhookEndpoint($this->company, ['created_by_user_id' => $clerk->id, 'url' => 'https://hooks.example.com/clerk']);

    $invoice = $this->postJson('/api/v1/invoices', webhookInvoiceBody($this), $this->h)->assertCreated()->json('data');
    $this->patchJson("/api/v1/customers/{$this->customer->id}", ['display_name' => 'Acme', 'phone' => '604-555-0100'], $this->h)->assertOk();

    // The owner's endpoint hears of everything; the clerk's of customers only,
    // though it subscribes to "*".
    expect(collect(queuedWebhookEvents($this->endpoint->id))->pluck('type')->all())->toContain('invoices.created', 'journal-entries.created', 'customers.updated')
        ->and(collect(queuedWebhookEvents($theirs->id))->pluck('type')->all())->toBe(['customers.updated'])
        ->and(json_encode(queuedWebhookEvents($theirs->id)))->not->toContain($invoice['invoice_no']);

    // Their role is narrowed further: nothing more from then on.
    app()->instance('current_company', $this->company);
    RolePermission::query()->where('activity', Activity::Customers->value)->delete();
    app(PermissionResolver::class)->flush();
    $this->customer->update(['phone' => '604-555-0101']);
    flushWebhookEvents();

    expect(queuedWebhookEvents($theirs->id))->toHaveCount(1)
        ->and(collect(queuedWebhookEvents($this->endpoint->id))->where('type', 'customers.updated'))->toHaveCount(2);
});

it('sends an endpoint registered with an API key only what that key\'s scopes cover', function () {
    ['key' => $salesKey] = CompanyApiKey::mint($this->company, 'Sales plug-in', $this->owner->id, ['customers:read', 'webhook-endpoints:write']);
    $registered = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->owner->id, 'created_by_api_key_id' => $salesKey->id, 'url' => 'https://hooks.example.com/plug-in']);

    $this->postJson('/api/v1/invoices', webhookInvoiceBody($this), $this->h)->assertCreated();
    $this->patchJson("/api/v1/customers/{$this->customer->id}", ['display_name' => 'Acme', 'phone' => '604-555-0100'], $this->h)->assertOk();

    // The owner who made the key may see everything; the key may read customers.
    expect(collect(queuedWebhookEvents($registered->id))->pluck('type')->all())->toBe(['customers.updated']);

    // The key expires: its endpoint is told nothing more.
    $salesKey->forceFill(['expires_at' => now()->subMinute()])->save();
    app()->instance('current_company', $this->company);
    $this->customer->update(['phone' => '604-555-0102']);
    flushWebhookEvents();

    expect(queuedWebhookEvents($registered->id))->toHaveCount(1);
});

it('sends nothing to an endpoint whose creator is gone, disabled or no longer a member', function (Closure $leave) {
    $admin = User::factory()->create(['email_verified_at' => now()]);
    $this->company->members()->attach($admin, ['role' => CompanyRole::Admin->value]);
    $theirs = makeWebhookEndpoint($this->company, ['created_by_user_id' => $admin->id, 'url' => 'https://hooks.example.com/theirs']);

    app()->instance('current_company', $this->company);
    $this->customer->update(['phone' => '604-555-0100']);
    flushWebhookEvents();
    expect(queuedWebhookEvents($theirs->id))->toHaveCount(1);

    // However it came about, and whether or not anything paused the endpoint.
    $leave($admin, $this->company);
    app(PermissionResolver::class)->flush();
    $this->customer->update(['phone' => '604-555-0101']);
    flushWebhookEvents();

    expect(queuedWebhookEvents($theirs->id))->toHaveCount(1)
        ->and(collect(queuedWebhookEvents($this->endpoint->id))->where('type', 'customers.updated'))->toHaveCount(2);
})->with([
    'removed from the organization' => [fn (User $user, Company $company) => $company->members()->detach($user)],
    'account disabled' => [fn (User $user) => $user->forceFill(['disabled_at' => now()])->save()],
    'account deleted' => [fn (User $user) => DB::table('webhook_endpoints')->where('created_by_user_id', $user->id)->update(['created_by_user_id' => null])],
]);

it('sends nothing to a paused or disabled endpoint', function (WebhookEndpointStatus $status) {
    $this->endpoint->forceFill(['status' => $status])->save();

    app()->instance('current_company', $this->company);
    Contact::create(['display_name' => 'Quiet', 'is_customer' => true]);
    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([WebhookEndpointStatus::Paused, WebhookEndpointStatus::Disabled]);

// ---- the cost when nobody is listening ---------------------------------------

it('asks once whether anyone is listening, and does nothing more when nobody is', function () {
    $quiet = Company::factory()->create();
    app()->instance('current_company', $quiet);
    app()->forgetScopedInstances();

    DB::enableQueryLog();

    foreach (range(1, 5) as $n) {
        $contact = Contact::create(['display_name' => "Contact {$n}", 'is_customer' => true]);
        $contact->update(['phone' => "604-555-010{$n}"]);
        $contact->bumpRowVersion();
    }
    PaymentTerm::create(['name' => 'Net 5', 'days' => 5])->delete();

    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'webhook_'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($queries->first())->toContain('exists')
        ->and(app(WebhookEventRecorder::class)->pending())->toBe([]);

    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('starts listening as soon as an endpoint is created, and stops when the last one goes', function () {
    $quiet = Company::factory()->create();
    app()->instance('current_company', $quiet);

    Contact::create(['display_name' => 'Before', 'is_customer' => true]);

    $endpoint = makeWebhookEndpoint($quiet);
    Contact::create(['display_name' => 'During', 'is_customer' => true]);
    flushWebhookEvents();

    expect(collect(queuedWebhookEvents($endpoint->id))->pluck('type')->all())->toBe(['customers.created']);

    $endpoint->forceFill(['status' => WebhookEndpointStatus::Paused])->save();
    Contact::create(['display_name' => 'After', 'is_customer' => true]);
    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $endpoint->id)->count())->toBe(1);
});

it('reports a failing check once and stops asking for a while, when the webhook tables aren\'t there yet', function () {
    Exceptions::fake();
    $asked = 0;

    // New code live before its migration has run: the table is missing.
    DB::connection()->beforeExecuting(function (string $query) use (&$asked) {
        if (str_contains($query, 'webhook_endpoints')) {
            $asked++;

            throw new RuntimeException('no such table: webhook_endpoints');
        }
    });

    $quiet = Company::factory()->create();
    app()->instance('current_company', $quiet);
    app()->forgetScopedInstances();
    $asked = 0;
    Exceptions::fake();

    foreach (range(1, 10) as $n) {
        $contact = Contact::create(['display_name' => "Contact {$n}", 'is_customer' => true]);
        $contact->update(['phone' => "604-555-01{$n}"]);
    }

    // Twenty writes, all saved; one query tried, one exception reported.
    expect(Contact::query()->where('display_name', 'like', 'Contact %')->count())->toBe(10)
        ->and($asked)->toBe(1);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'no such table: webhook_endpoints');
});

// ---- recording never breaks the write ---------------------------------------

it('reports and swallows a failure to queue deliveries, leaving the write in place', function () {
    Exceptions::fake();

    app()->bind(WebhookDeliveries::class, fn () => new class
    {
        public function queueEvents(array $events): void
        {
            throw new RuntimeException('the delivery table is on fire');
        }
    });

    $this->postJson('/api/v1/customers', ['display_name' => 'Still saved'], $this->h)->assertCreated();

    expect(Contact::query()->withoutGlobalScopes()->where('display_name', 'Still saved')->exists())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'the delivery table is on fire');
});

it('reports and swallows a failure while noticing a change', function () {
    Exceptions::fake();

    app()->bind(WebhookEventRecorder::class, fn () => new class
    {
        public function record(): void
        {
            throw new RuntimeException('recorder down');
        }
    });

    app()->instance('current_company', $this->company);
    $contact = Contact::create(['display_name' => 'Unbothered', 'is_customer' => true]);
    $contact->update(['email' => 'still@example.com']);
    $contact->delete();

    expect($contact->trashed())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'recorder down');
});

it('flushes early on a long run instead of holding every event in memory', function () {
    app()->instance('current_company', $this->company);

    foreach (range(1, 501) as $n) {
        PaymentTerm::create(['name' => "Term {$n}", 'days' => $n % 300]);
    }

    // The first 500 were handed over when the buffer filled; one is still held.
    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(500)
        ->and(app(WebhookEventRecorder::class)->pending())->toHaveCount(1);
});
