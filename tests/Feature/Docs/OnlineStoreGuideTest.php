<?php

use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\TaxCode;

/*
 * "Syncing an online store (beta)" in docs/api-v1.md gives plug-in authors a PHP
 * function to copy, which turns a WooCommerce order into the body of
 * POST /sales-receipts. These tests take the function out of the guide and run
 * it: on the guide's own order, whose request the guide prints next to it, and
 * through the API on the orders that are hard to get to the cent.
 */

beforeEach(function () {
    $guide = (string) file_get_contents(base_path('docs/api-v1.md'));
    $start = strpos($guide, "\n### 5.6 Syncing an online store (beta)\n");
    expect($start)->toBeInt();
    $this->section = substr($guide, (int) $start, (int) strpos($guide, "\n## 6. ", (int) $start) - (int) $start);

    expect(preg_match('/^function lineledgerCents\(.*?^}\n\nfunction lineledgerSalesReceipt\(.*?^}$/ms', $this->section, $code))->toBe(1);

    if (! function_exists('lineledgerSalesReceipt')) {
        eval($code[0]);
    }

    $this->order = [
        'id' => 7, 'number' => '7', 'currency' => 'CAD', 'prices_include_tax' => false, 'customer_id' => 0,
        'payment_method' => 'stripe', 'transaction_id' => 'ch_7', 'date_paid_gmt' => '2026-03-11T18:00:00',
        'line_items' => [], 'shipping_lines' => [], 'fee_lines' => [],
    ];
});

it('gives the request the guide prints for its WooCommerce order', function () {
    expect(preg_match('/```json\n(\{\n  "id": 1042,.*?)```/s', $this->section, $order))->toBe(1)
        ->and(preg_match('/Idempotency-Key: order-1042-1" \\\\\n  -d \'(.*?)\'/s', $this->section, $request))->toBe(1)
        ->and(preg_match('/^\$map = (\[.*?^\]);$/ms', $this->section, $map))->toBe(1);

    $body = lineledgerSalesReceipt(json_decode($order[1], true, flags: JSON_THROW_ON_ERROR), eval("return {$map[1]};"));

    expect($body)->toEqual(json_decode($request[1], true, flags: JSON_THROW_ON_ERROR));
});

it('records what the customer paid, to the cent', function (array $order, int $lineCount) {
    $company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $owner = actAsCompanyOwner($company);
    ['plaintext' => $key] = CompanyApiKey::mint($company, 'Shop', $owner->id);

    app()->instance('current_company', $company);
    $sales = Account::query()->where('code', '4000')->firstOrFail()->id;
    $codes = TaxCode::query()->whereIn('code', ['GST', 'PST-BC'])->pluck('id', 'code');
    $map = [
        'timezone' => 'America/Vancouver',
        'accounts' => ['line_items' => $sales, 'shipping_lines' => $sales, 'fee_lines' => $sales],
        'gateways' => ['stripe' => [
            'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail()->id,
            'payment_method_id' => null,
        ]],
        // Rates 8 and 9 are two the shop charges separately and the books don't.
        'tax_codes' => [3 => $codes['GST'], 4 => $codes['PST-BC'], 8 => $codes['PST-BC'], 9 => $codes['PST-BC']],
        'contacts' => [25 => Contact::create(['display_name' => 'Maya Chen', 'is_customer' => true])->id],
    ];
    app()->forgetInstance('current_company');

    $body = lineledgerSalesReceipt([...$this->order, ...$order], $map);

    $this->withHeaders(['Authorization' => "Bearer {$key}"])
        ->postJson('/api/v1/sales-receipts', $body)
        ->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.receipt_date', '2026-03-11')
        ->assertJsonPath('data.total_cents', lineledgerCents($order['total']))
        ->assertJsonCount($lineCount, 'data.lines');
})->with([
    'a price that does not divide into cents, with a coupon' => [[
        'total' => '8.96',
        'line_items' => [['name' => 'Sticker', 'quantity' => 3, 'subtotal' => '10.00', 'subtotal_tax' => '1.20', 'total' => '8.00', 'total_tax' => '0.96', 'taxes' => [['id' => 3, 'total' => '0.40'], ['id' => 4, 'total' => '0.56']]]],
    ], 1],
    // Each entry in `taxes` also has the tax before coupons, which is empty for shipping.
    'the taxes as WooCommerce sends them' => [[
        'total' => '30.91',
        'line_items' => [['name' => 'Mug', 'quantity' => 1, 'subtotal' => '24.00', 'subtotal_tax' => '2.88', 'total' => '21.60', 'total_tax' => '2.59', 'taxes' => [['id' => 3, 'total' => '1.08', 'subtotal' => '1.20'], ['id' => 4, 'total' => '1.51', 'subtotal' => '1.68']]]],
        'shipping_lines' => [['method_title' => 'Courier', 'total' => '6.00', 'total_tax' => '0.72', 'taxes' => [['id' => 3, 'total' => '0.30', 'subtotal' => ''], ['id' => 4, 'total' => '0.42', 'subtotal' => '']]]],
    ], 2],
    'prices that include tax, with a coupon' => [[
        'total' => '13.48',
        'prices_include_tax' => true,
        'customer_id' => 25,
        'line_items' => [['name' => 'Coaster', 'quantity' => 3, 'subtotal' => '13.37', 'subtotal_tax' => '1.60', 'total' => '12.04', 'total_tax' => '1.44', 'taxes' => [['id' => 3, 'total' => '0.60'], ['id' => 4, 'total' => '0.84']]]],
    ], 1],
    'a free gift, a fee taken off, and shipping without tax' => [[
        'total' => '31.40',
        'line_items' => [
            ['name' => 'Mug', 'quantity' => 1, 'subtotal' => '24.00', 'subtotal_tax' => '2.88', 'total' => '24.00', 'total_tax' => '2.88', 'taxes' => [['id' => 3, 'total' => '1.20'], ['id' => 4, 'total' => '1.68']]],
            ['name' => 'Free sticker', 'quantity' => 1, 'subtotal' => '3.00', 'subtotal_tax' => '0.36', 'total' => '0.00', 'total_tax' => '0.00', 'taxes' => [['id' => 3, 'total' => '0.00'], ['id' => 4, 'total' => '0.00']]],
        ],
        'shipping_lines' => [['method_title' => 'Courier', 'total' => '6.76', 'total_tax' => '0.00', 'taxes' => []]],
        'fee_lines' => [['name' => 'Loyalty', 'total' => '-2.00', 'total_tax' => '-0.24', 'taxes' => [['id' => 3, 'total' => '-0.10'], ['id' => 4, 'total' => '-0.14']]]],
    ], 4],
    'three rates on a line, two of them one tax code, in more than two decimals' => [[
        'total' => '11.50',
        'line_items' => [['name' => 'Mug', 'quantity' => 1, 'subtotal' => '10.00', 'subtotal_tax' => '1.50', 'total' => '10.00', 'total_tax' => '1.50', 'taxes' => [['id' => 3, 'total' => '0.500000'], ['id' => 8, 'total' => '0.600000'], ['id' => 9, 'total' => '0.400000']]]],
    ], 1],
    'an order the shop rounded as a whole' => [[
        'total' => '22.39',
        'line_items' => [['name' => 'Mug', 'quantity' => 1, 'subtotal' => '20.00', 'subtotal_tax' => '2.40', 'total' => '20.00', 'total_tax' => '2.40', 'taxes' => [['id' => 3, 'total' => '1.00'], ['id' => 4, 'total' => '1.40']]]],
    ], 2],
]);

it('stops instead of recording a sale it can not map', function (array $order, string $message) {
    $line = ['name' => 'Mug', 'quantity' => 1, 'subtotal' => '10.00', 'subtotal_tax' => '0.50', 'total' => '10.00', 'total_tax' => '0.50', 'taxes' => [['id' => 3, 'total' => '0.50']]];
    $map = [
        'timezone' => 'America/Vancouver',
        'accounts' => ['line_items' => 1, 'shipping_lines' => 1, 'fee_lines' => 1],
        'gateways' => ['stripe' => ['deposit_to_account_id' => 1, 'payment_method_id' => 1]],
        'tax_codes' => [3 => 1, 4 => 2, 5 => 3],
        'contacts' => [],
    ];

    expect(fn () => lineledgerSalesReceipt([
        ...$this->order,
        'total' => $order['total'] ?? '10.50',
        'line_items' => [[...$line, 'taxes' => $order['taxes'] ?? $line['taxes']]],
    ], $map))->toThrow(RuntimeException::class, $message);
})->with([
    'a tax rate nobody mapped' => [['taxes' => [['id' => 99, 'total' => '0.50']]], 'Tax rate 99 has no tax code.'],
    'three tax codes on a line' => [['taxes' => [['id' => 3, 'total' => '0.20'], ['id' => 4, 'total' => '0.20'], ['id' => 5, 'total' => '0.10']]], 'A line has room for two tax codes.'],
    'lines that are nowhere near the total' => [['total' => '12.50'], 'The lines of order 7 are 200 cents away from its total.'],
]);
