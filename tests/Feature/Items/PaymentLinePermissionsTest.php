<?php

use App\Actions\Recurring\SaveRecurringDocument;
use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\ItemType;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Enums\ReceiptStatus;
use App\Exceptions\Api\ProblemException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\MembershipRole;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\Access\PermissionResolver;
use App\Services\Posting\InvoicePoster;
use App\Support\Access\Grant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);

    $this->customer = Contact::factory()->customer()->create();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->method = PaymentMethod::query()->firstOrFail();
    $item = fn (string $name): Item => Item::factory()->create([
        'name' => $name, 'type' => ItemType::Payment, 'income_account_id' => null,
        'deposit_account_id' => $this->uf->id, 'payment_method_id' => $this->method->id, 'default_price_cents' => 0,
    ]);
    $this->deposit = $item('Deposit received');
    $this->cash = $item('Cash received');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * An invoice's data: one sale line, then a line per payment ([item, cents]).
 *
 * @param  list<array{Item, int}>  $payments
 * @param  array<string, mixed>  $header
 * @return array<string, mixed>
 */
function paymentLineData(array $payments, array $header = [], int $saleCents = 10000): array
{
    return $header + [
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [
            ['account_id' => test()->income->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => $saleCents],
            ...array_map(fn (array $payment): array => ['item_id' => $payment[0]->id, 'unit_price_cents' => $payment[1]], $payments),
        ],
    ];
}

/** An invoice the owner made with a 40.00 payment line, posted or left a draft. */
function ownersInvoiceWithPayment(bool $posted): Invoice
{
    test()->actingAs(test()->owner);
    $invoice = app(SaveInvoice::class)->handle(paymentLineData([[test()->deposit, 4000]]));

    if ($posted) {
        app(InvoicePoster::class)->post($invoice);
    }

    return $invoice->fresh();
}

/** A member who works on invoices and may take only the given actions on payments received. */
function invoiceMemberWithReceipts(PermissionAction ...$actions): User
{
    $company = test()->company;
    $role = Role::query()->create(['company_id' => $company->id, 'name' => 'Role '.uniqid()]);
    $grants = [Activity::Invoices->value => [PermissionAction::View, PermissionAction::Create, PermissionAction::Modify], Activity::Receipts->value => $actions];

    foreach ($grants as $activity => $allowed) {
        if ($allowed !== []) {
            $role->permissions()->create(['company_id' => $company->id] + RolePermission::attributesFor(Activity::from($activity), Grant::partial(...$allowed)));
        }
    }

    $user = User::factory()->create(['email_verified_at' => now()]);
    $membership = $company->memberships()->create(['user_id' => $user->id, 'role' => CompanyRole::Custom, 'sections' => []]);
    MembershipRole::query()->create(['company_id' => $company->id, 'company_member_id' => $membership->id, 'role_id' => $role->id]);
    app(PermissionResolver::class)->flush();

    return $user;
}

/** Bearer headers for a key with the scopes, made by $creator. */
function paymentLineKey(array $scopes, ?User $creator = null): array
{
    ['plaintext' => $plain] = CompanyApiKey::mint(test()->company, 'Test', $creator?->id, $scopes);
    Auth::forgetGuards();
    app()->forgetInstance('current_company');

    return ['Authorization' => "Bearer {$plain}"];
}

function paymentOf(Invoice $invoice): ?CustomerReceipt
{
    return CustomerReceipt::withoutGlobalScopes()->where('paid_on_invoice_id', $invoice->id)->first();
}

it('refuses a payment line on a new draft from a role that can’t record payments', function () {
    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::Sales));

    expect(fn () => app(SaveInvoice::class)->handle(paymentLineData([[$this->deposit, 4000]])))
        ->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0);
});

it('takes a payment line from a role that can record payments', function () {
    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::AccountsReceivable));

    $invoice = app(SaveInvoice::class)->handle(paymentLineData([[$this->deposit, 4000]]));
    app(InvoicePoster::class)->post($invoice);

    expect(paymentOf($invoice)?->amount_cents)->toBe(4000);
});

it('lets the rest of an invoice with a payment line be edited without payment permission', function (bool $posted) {
    $invoice = ownersInvoiceWithPayment($posted);
    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::Sales));

    $invoice = app(SaveInvoice::class)->handle(paymentLineData([[$this->deposit, 4000]], ['memo' => 'Thanks'], 12000), $invoice);
    if ($posted) {
        app(InvoicePoster::class)->repost($invoice);
    }

    expect($invoice->fresh())->total_cents->toBe(12000)->memo->toBe('Thanks')
        ->and(paymentOf($invoice)?->amount_cents)->toBe($posted ? 4000 : null);
})->with(['draft' => false, 'posted' => true]);

it('needs the matching payment permission for each change to a payment line', function (array $holds, array $payments, bool $allowed) {
    $invoice = ownersInvoiceWithPayment(true);
    $this->actingAs(invoiceMemberWithReceipts(PermissionAction::View, ...$holds));
    $payments = array_map(fn (array $p): array => [$this->{$p[0]}, $p[1]], $payments);
    $save = fn () => app(SaveInvoice::class)->handle(paymentLineData($payments), $invoice->fresh());

    $allowed
        ? expect($save()->lines()->where('line_type', 'payment')->count())->toBe(count($payments))
        : expect($save)->toThrow(ValidationException::class);
})->with([
    'add without create' => [[PermissionAction::Modify, PermissionAction::Delete], [['deposit', 4000], ['cash', 100]], false],
    'add with create' => [[PermissionAction::Create], [['deposit', 4000], ['cash', 100]], true],
    'add another of the same item' => [[PermissionAction::Modify], [['deposit', 4000], ['deposit', 100]], false],
    'amount without modify' => [[PermissionAction::Create, PermissionAction::Delete], [['deposit', 2500]], false],
    'amount with modify' => [[PermissionAction::Modify], [['deposit', 2500]], true],
    'item without modify' => [[PermissionAction::Create, PermissionAction::Delete], [['cash', 4000]], false],
    'item with modify' => [[PermissionAction::Modify], [['cash', 4000]], true],
    'remove without delete' => [[PermissionAction::Create, PermissionAction::Modify], [], false],
    'remove with delete' => [[PermissionAction::Delete], [], true],
]);

it('keeps the customer and date of an invoice with a payment line for someone who can change payments', function (array $change) {
    $invoice = ownersInvoiceWithPayment(true);
    $header = $change === ['customer'] ? ['contact_id' => Contact::factory()->customer()->create()->id] : $change;

    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::Sales));
    expect(fn () => app(SaveInvoice::class)->handle(paymentLineData([[$this->deposit, 4000]], $header), $invoice->fresh()))->toThrow(ValidationException::class);

    $this->actingAs(invoiceMemberWithReceipts(PermissionAction::View, PermissionAction::Modify));
    $saved = app(SaveInvoice::class)->handle(paymentLineData([[$this->deposit, 4000]], $header), $invoice->fresh());
    app(InvoicePoster::class)->repost($saved);

    expect(paymentOf($saved))->contact_id->toBe($saved->contact_id)->receipt_date->toDateString()->toBe($saved->invoice_date->toDateString());
})->with(['customer' => [['customer']], 'date' => [['invoice_date' => '2026-06-05']]]);

it('leaves the payment’s account and method alone when someone without payment permission saves', function () {
    $invoice = ownersInvoiceWithPayment(true);
    $other = PaymentMethod::query()->whereKeyNot($this->method->id)->firstOrFail();
    $this->deposit->update(['deposit_account_id' => $this->bank->id, 'payment_method_id' => $other->id]);

    $save = function () use ($invoice): void {
        app(InvoicePoster::class)->repost(app(SaveInvoice::class)->handle(paymentLineData([[$this->deposit, 4000]]), $invoice->fresh()));
    };

    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::Sales));
    $save();
    expect(paymentOf($invoice))->deposit_to_account_id->toBe($this->uf->id)->payment_method_id->toBe($this->method->id);

    $this->actingAs($this->owner);
    $save();
    expect(paymentOf($invoice))->deposit_to_account_id->toBe($this->bank->id)->payment_method_id->toBe($other->id);
});

it('leaves voiding the whole invoice to invoice permission', function () {
    $invoice = ownersInvoiceWithPayment(true);
    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::Sales));

    app(InvoicePoster::class)->void($invoice);

    expect(paymentOf($invoice)->status)->toBe(ReceiptStatus::Void);
});

it('doesn’t limit work nobody is signed in for', function () {
    Auth::forgetGuards();

    expect(app(SaveInvoice::class)->handle(paymentLineData([[$this->deposit, 4000]]))->lines)->toHaveCount(2);
});

it('takes no payment line on a recurring invoice', function () {
    app(SaveRecurringDocument::class)->handle([
        'document_type' => 'invoice', 'contact_id' => $this->customer->id, 'frequency' => 'monthly',
        'start_date' => '2026-06-01', 'day_of_month' => 1, 'end_type' => 'never',
        'lines' => [['item_id' => $this->deposit->id, 'account_id' => $this->uf->id, 'quantity' => '1', 'unit_price_cents' => 4000]],
    ]);
})->throws(ValidationException::class);

it('needs receipts:write on an API key for a payment line, on a draft too', function (string $query) {
    $data = paymentLineData([[$this->deposit, 4000]]);

    $this->postJson('/api/v1/invoices'.$query, $data, paymentLineKey(['invoices:write']))
        ->assertStatus(403)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, '/insufficient-scope'));
    expect(Invoice::withoutGlobalScopes()->count())->toBe(0);

    $this->postJson('/api/v1/invoices'.$query, $data, paymentLineKey(['invoices:write', 'receipts:write']))->assertStatus(201);
})->with(['posted' => '', 'draft' => '?draft=true']);

it('caps a payment line sent by an API key at what its creator may do', function () {
    $sales = predefinedRoleMember($this->company, PredefinedRole::Sales);

    $this->postJson('/api/v1/invoices', paymentLineData([[$this->deposit, 4000]]), paymentLineKey([], $sales))
        ->assertStatus(403)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, '/insufficient-permission'));
});

it('lets an API key without receipts:write update the rest of the invoice', function () {
    $invoice = ownersInvoiceWithPayment(true);
    $headers = paymentLineKey(['invoices:write']);
    $url = "/api/v1/invoices/{$invoice->id}";

    $this->putJson($url, paymentLineData([[$this->deposit, 4000]], [], 12000), $headers)
        ->assertSuccessful()->assertJsonPath('data.total_cents', 12000)->assertJsonPath('data.amount_paid_cents', 4000);
    $this->putJson($url, paymentLineData([[$this->deposit, 5000]], [], 12000), $headers)->assertStatus(403);
    $this->putJson($url, paymentLineData([], [], 12000), $headers)->assertStatus(403);

    expect(paymentOf($invoice)->amount_cents)->toBe(4000);
});

it('holds a batch operation to the same rule', function () {
    $response = $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'POST', 'path' => '/invoices', 'body' => paymentLineData([[$this->deposit, 4000]])],
    ]], paymentLineKey(['invoices:write']));

    expect($response->json('results.0.status') ?? $response->json('data.0.status'))->toBe(403)
        ->and(Invoice::withoutGlobalScopes()->count())->toBe(0);
});

it('holds an MCP connection to the same rule', function () {
    $save = fn (): Invoice => app(SaveInvoice::class)->handle(paymentLineData([[$this->deposit, 4000]]));

    // Signed in with an API key: its scopes count.
    Auth::forgetGuards();
    bindMcpTenant($this->company, ['invoices:write']);
    expect($save)->toThrow(ProblemException::class);
    bindMcpTenant($this->company, ['invoices:write', 'receipts:write']);
    expect($save()->exists)->toBeTrue();

    // Signed in as a member over OAuth: their role counts.
    app()->forgetInstance('current_api_key');
    Auth::shouldUse('api');
    Auth::guard('api')->setUser(predefinedRoleMember($this->company, PredefinedRole::Sales));
    expect($save)->toThrow(ValidationException::class);
});

it('offers Payment items on the invoice form only to someone who can record payments', function () {
    $offered = fn (User $user): bool => collect(Livewire::actingAs($user)
        ->test('pages::invoices.form', ['company' => $this->company])->instance()->itemOptions())->contains('id', $this->deposit->id);

    expect($offered($this->owner))->toBeTrue()
        ->and($offered(predefinedRoleMember($this->company, PredefinedRole::Sales)))->toBeFalse();
});

it('shows a saved payment line read-only to someone who can’t change payments, and saves the rest', function () {
    $invoice = ownersInvoiceWithPayment(true);
    $form = fn (User $user) => Livewire::actingAs($user)->test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice->fresh()]);

    $sales = predefinedRoleMember($this->company, PredefinedRole::Sales);
    $form($sales)
        ->assertSeeHtml('data-test="payment-line-locked"')
        ->assertDontSeeHtml('wire:model.live="lines.1.unit_price"')
        ->assertSee('Deposit received')
        ->set('lines.0.unit_price', '120.00')
        ->call('postInvoice')
        ->assertHasNoErrors();
    expect($invoice->fresh()->total_cents)->toBe(12000);

    $form($sales)->set('lines.1.unit_price', '50.00')->call('postInvoice')->assertHasErrors('lines');
    expect(paymentOf($invoice)->amount_cents)->toBe(4000);
});

it('leaves a saved payment line editable for someone who can change payments', function () {
    $invoice = ownersInvoiceWithPayment(true);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])
        ->assertDontSeeHtml('data-test="payment-line-locked"')
        ->assertSeeHtml('wire:model.live="lines.1.unit_price"')
        ->set('lines.1.unit_price', '50.00')
        ->call('postInvoice')
        ->assertHasNoErrors();

    expect(paymentOf($invoice)->amount_cents)->toBe(5000);
});
