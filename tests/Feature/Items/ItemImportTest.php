<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\ItemType;
use App\Models\Account;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Migration\Importers\ItemsImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);
    $this->actingAs($this->user);

    // Deterministic accounts to reference by code (avoids depending on which
    // codes the seeded chart happens to use).
    $this->income = makeItemTestAccount('9001', 'Test Sales', AccountSubtype::Income);
    $this->invAsset = makeItemTestAccount('9002', 'Test Inventory', AccountSubtype::Inventory);
    $this->cogs = makeItemTestAccount('9003', 'Test COGS', AccountSubtype::CostOfGoodsSold);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function makeItemTestAccount(string $code, string $name, AccountSubtype $subtype): Account
{
    return Account::create([
        'code' => $code,
        'name' => $name,
        'type' => $subtype->type(),
        'subtype' => $subtype,
        'normal_balance' => $subtype->type()->normalBalance(),
        'is_active' => true,
    ]);
}

function itemsCsvUpload(string $body): UploadedFile
{
    return UploadedFile::fake()->createWithContent('items.csv', $body);
}

it('streams a downloadable items template', function () {
    $response = $this->get(route('lists.template', ['company' => $this->company->slug, 'list' => 'items']));

    $response->assertOk();
    $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

    expect($response->streamedContent())->toContain('sku,name,description,type,item_category');
});

it('imports an item, resolving accounts, type, tax code, and auto-creating its category', function () {
    $taxCode = TaxCode::query()->where('is_active', true)->firstOrFail();

    $csv = "sku,name,description,type,item_category,is_inventory,income_account_code,expense_account_code,inventory_asset_account_code,cogs_account_code,default_price,default_tax_code,reorder_point\n"
        ."SVC-1,Consulting,Hourly,service,Brand New Cat,no,9001,,,,150.00,{$taxCode->code},\n";

    $component = Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->set('importFile', itemsCsvUpload($csv))
        ->call('previewImport');

    expect($component->get('importErrors'))->toBe([]);
    expect(collect($component->get('importPreviewRows'))->where('action', 'create'))->toHaveCount(1);

    $component->call('runImport');

    $item = Item::query()->where('sku', 'SVC-1')->first();
    expect($item)->not->toBeNull();
    expect($item->type)->toBe(ItemType::Service);
    expect($item->income_account_id)->toBe($this->income->id);
    expect($item->default_tax_code_id)->toBe($taxCode->id);
    expect($item->default_price_cents)->toBe(15000);

    // The referenced category did not exist and was auto-created.
    $category = ItemCategory::query()->where('name', 'Brand New Cat')->first();
    expect($category)->not->toBeNull();
    expect($item->item_category_id)->toBe($category->id);
});

it('imports an inventory item with its inventory and COGS accounts', function () {
    $csv = "sku,name,description,type,item_category,is_inventory,income_account_code,expense_account_code,inventory_asset_account_code,cogs_account_code,default_price,default_tax_code,reorder_point\n"
        ."WIDGET-1,Widget,,inventory,,yes,9001,,9002,9003,49.99,,5\n";

    Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->set('importFile', itemsCsvUpload($csv))
        ->call('runImport');

    $item = Item::query()->where('sku', 'WIDGET-1')->first();
    expect($item)->not->toBeNull();
    expect($item->type)->toBe(ItemType::Inventory);
    expect($item->track_inventory)->toBeTrue();
    expect($item->inventory_asset_account_id)->toBe($this->invAsset->id);
    expect($item->cogs_account_id)->toBe($this->cogs->id);
});

it('skips an item whose SKU already exists', function () {
    Item::create([
        'name' => 'Existing Item',
        'sku' => 'EXIST-1',
        'type' => ItemType::Service,
        'income_account_id' => $this->income->id,
        'default_price_cents' => 0,
        'is_active' => true,
    ]);

    $csv = "sku,name,description,type,item_category,is_inventory,income_account_code,expense_account_code,inventory_asset_account_code,cogs_account_code,default_price,default_tax_code,reorder_point\n"
        ."EXIST-1,Renamed By Import,,service,,no,9001,,,,10.00,,\n"
        ."NEW-1,Fresh Item,,service,,no,9001,,,,20.00,,\n";

    $component = Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->set('importFile', itemsCsvUpload($csv))
        ->call('previewImport');

    expect(collect($component->get('importPreviewRows'))->where('action', 'create'))->toHaveCount(1);
    expect($component->get('importSummary')['skipped_existing'])->toBe(1);

    $component->call('runImport');

    expect(Item::query()->where('sku', 'EXIST-1')->count())->toBe(1);
    expect(Item::query()->where('sku', 'EXIST-1')->first()->name)->toBe('Existing Item');
    expect(Item::query()->where('sku', 'NEW-1')->exists())->toBeTrue();
});

it('errors and creates nothing when an account code is unknown', function () {
    $csv = "sku,name,description,type,item_category,is_inventory,income_account_code,expense_account_code,inventory_asset_account_code,cogs_account_code,default_price,default_tax_code,reorder_point\n"
        ."BAD-1,Bad Account Item,,service,,no,9999,,,,10.00,,\n";

    $component = Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->set('importFile', itemsCsvUpload($csv))
        ->call('runImport');

    expect($component->get('importErrors'))->not->toBe([]);
    expect(Item::query()->where('sku', 'BAD-1')->exists())->toBeFalse();
});

it('reads prices, percentages and reorder points as written', function () {
    $csv = "sku,name,type,default_price,reorder_point\n"
        ."A,Widget,service,\"1 249,50\",\"1,200\"\n"
        ."B,Wholesale,discount,\"-12,5%\",\n"
        ."C,Coupon,discount,\"-5,00\",\n"
        ."D,Pallet,service,\"1.200\",\"1.200\"\n"
        ."E,Free,service,,\n";

    Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->set('importFile', itemsCsvUpload($csv))
        ->call('runImport')
        ->assertSet('importErrors', []);

    $item = fn (string $sku): Item => Item::query()->where('sku', $sku)->sole();

    // The decimal commas settle it: 1,200 is 1.2 and 1.200 is 1200.
    expect($item('A'))->default_price_cents->toBe(124950)->reorder_point->toBe('1.2000')
        ->and($item('B'))->default_rate_pct->toBe('12.5000')->default_price_cents->toBe(0)
        ->and($item('C'))->default_price_cents->toBe(500)
        ->and($item('D'))->default_price_cents->toBe(120000)->reorder_point->toBe('1200.0000')
        ->and($item('E'))->default_price_cents->toBe(0)->reorder_point->toBeNull();
});

it('reports a price or reorder point it cannot read instead of importing a zero', function (string $row, string $message) {
    Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->set('importFile', itemsCsvUpload("sku,name,type,default_price,reorder_point\nA,Widget,{$row}\n"))
        ->call('runImport')
        ->assertSet('importErrors', [['row' => 2, 'message' => $message]]);

    expect(Item::query()->where('sku', 'A')->exists())->toBeFalse();
})->with([
    'price' => ['service,call us,', "Could not read default_price 'call us' as a number."],
    'percentage' => ['discount,ten%,', "Could not read default_price 'ten%' as a number."],
    'reorder point' => ['service,10.00,a dozen', "Could not read reorder_point 'a dozen' as a number."],
]);

it('imports a QuickBooks item list but for the rows there is no item for, and names them', function () {
    $csv = "sku,name,type,default_price,income_account_code\n"
        ."A,Consulting,Service,150.00,\n"
        .",Widget,Inventory Part,20.00,\n"
        .",Kit,Group,,\n"
        .",Lines so far,Subtotal,,\n"
        .",Deposit received,Payment,,\n"
        .",Delivery,Other Charge,15.00,\n"
        ."A,HST,Sales Tax Item,13.0%,no such account\n"
        .",GST and PST,SALES TAX GROUP,12.0%,\n"
        .",Van,Fixed Asset,,\n"
        .",Fuel surcharge,Other Charge,5.0%,\n";

    $file = itemsCsvUpload($csv);
    $result = app(ItemsImporter::class)->previewForCompany($file->getRealPath(), $this->company);

    expect($result->errors)->toBe([])
        ->and(collect($result->previewRows)->where('action', '!=', 'create')->pluck('action', 'name')->all())->toBe([
            'HST' => 'left out (no such item type)',
            'GST and PST' => 'left out (no such item type)',
            'Van' => 'left out (no such item type)',
            'Fuel surcharge' => 'left out (price is a percentage)',
        ])
        ->and($result->warnings)->toBe([
            'Left out, because LineLedger has no items of these QuickBooks types: HST (Sales Tax Item), GST and PST (SALES TAX GROUP), Van (Fixed Asset). Set taxes up as tax codes, and add assets on the Fixed assets page.',
            'Left out, because only a discount can have a percentage for its price: Fuel surcharge (5.0%). Add them yourself if you need them.',
        ]);

    Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->set('importFile', itemsCsvUpload($csv))
        ->call('previewImport')
        ->assertSee('HST (Sales Tax Item)')
        ->call('runImport')
        ->assertSet('importErrors', []);

    expect(Item::query()->orderBy('id')->get()->map(fn (Item $item): array => [$item->name, $item->type])->all())->toBe([
        ['Consulting', ItemType::Service],
        ['Widget', ItemType::Inventory],
        ['Kit', ItemType::Bundle],
        ['Lines so far', ItemType::Subtotal],
        ['Deposit received', ItemType::Payment],
        ['Delivery', ItemType::OtherCharge],
    ]);
});

it('still reports a type neither LineLedger nor QuickBooks has', function () {
    Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->set('importFile', itemsCsvUpload("name,type\nConsulting,Service\nHST,Sales Tax Item\nWidget,Servcie\n"))
        ->call('runImport')
        ->assertCount('importErrors', 1)
        ->assertSet('importErrors.0.row', 4)
        ->assertSee("Unknown type 'servcie'");

    expect(Item::query()->count())->toBe(0);
});
