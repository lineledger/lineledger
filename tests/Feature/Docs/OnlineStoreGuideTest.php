<?php

use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\TaxCode;

/*
 * "Syncing an online store (beta)" in docs/api-v1.md gives plug-in authors two PHP
 * functions to copy: one turns a WooCommerce order into the body of
 * POST /sales-receipts, the other a refund into the body of its /refund. These
 * tests take the functions out of the guide and run them: on the guide's own
 * order and refund, whose requests the guide prints next to them, and through
 * the API on the ones that are hard to get to the cent.
 */

/** The choices of "Map the shop to the books", for an organization in British Columbia. */
function onlineStoreMap(Company $company): array
{
    app()->instance('current_company', $company);
    $sales = Account::query()->where('code', '4000')->firstOrFail()->id;
    $codes = TaxCode::query()->whereIn('code', ['GST', 'PST-BC'])->pluck('id', 'code');
    $giftCards = Account::query()->create(['code' => '2350', 'name' => 'Gift cards', 'type' => AccountSubtype::CurrentLiability->type(), 'subtype' => AccountSubtype::CurrentLiability, 'normal_balance' => AccountSubtype::CurrentLiability->type()->normalBalance(), 'is_active' => true]);
    $gateway = [
        'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail()->id,
        'payment_method_id' => null,
    ];
    $map = [
        'timezone' => 'America/Vancouver',
        'accounts' => ['line_items' => $sales, 'shipping_lines' => $sales, 'fee_lines' => $sales, 'gift_cards' => $giftCards->id],
        'gateways' => ['stripe' => $gateway, '' => $gateway],
        // Rates 8 and 9 are two the shop charges separately and the books don't.
        'tax_codes' => [3 => $codes['GST'], 4 => $codes['PST-BC'], 8 => $codes['PST-BC'], 9 => $codes['PST-BC']],
        'contacts' => [25 => Contact::create(['display_name' => 'Maya Chen', 'is_customer' => true])->id],
        'guests' => Contact::create(['display_name' => 'Online store guests', 'is_customer' => true])->id,
    ];
    app()->forgetInstance('current_company');

    return $map;
}

beforeEach(function () {
    $guide = (string) file_get_contents(base_path('docs/api-v1.md'));
    $start = strpos($guide, "\n### 5.6 Syncing an online store (beta)\n");
    expect($start)->toBeInt();
    $this->section = substr($guide, (int) $start, (int) strpos($guide, "\n## 6. ", (int) $start) - (int) $start);

    expect(preg_match('/^function lineledgerCents\(.*?^}\n\nfunction lineledgerSalesReceipt\(.*?^}$/ms', $this->section, $code))->toBe(1);

    expect(preg_match('/^function lineledgerRefund\(.*?^}$/ms', $this->section, $refundCode))->toBe(1)
        ->and(preg_match('/^\$map = (\[.*?^\]);$/ms', $this->section, $map))->toBe(1);

    if (! function_exists('lineledgerSalesReceipt')) {
        eval($code[0].$refundCode[0]);
    }

    $this->guideMap = eval("return {$map[1]};");

    $this->order = [
        'id' => 7, 'number' => '7', 'currency' => 'CAD', 'prices_include_tax' => false, 'customer_id' => 0,
        'payment_method' => 'stripe', 'transaction_id' => 'ch_7', 'date_paid_gmt' => '2026-03-11T18:00:00',
        'line_items' => [], 'shipping_lines' => [], 'fee_lines' => [],
    ];
});

it('gives the request the guide prints for its WooCommerce order', function () {
    expect(preg_match('/```json\n(\{\n  "id": 1042,.*?)```/s', $this->section, $order))->toBe(1)
        ->and(preg_match('/Idempotency-Key: order-1042-1" \\\\\n  -d \'(.*?)\'/s', $this->section, $request))->toBe(1);

    $body = lineledgerSalesReceipt(json_decode($order[1], true, flags: JSON_THROW_ON_ERROR), $this->guideMap);

    expect($body)->toEqual(json_decode($request[1], true, flags: JSON_THROW_ON_ERROR));
});

it('gives the requests the guide prints for its orders that come to 0.00', function () {
    expect(preg_match('/```json\n(\{\n  "id": 1046,.*?)```/s', $this->section, $giftCard))->toBe(1)
        ->and(preg_match('/Idempotency-Key: order-1045-1" \\\\\n  -d \'(.*?)\'/s', $this->section, $couponRequest))->toBe(1)
        ->and(preg_match('/Idempotency-Key: order-1046-1" \\\\\n  -d \'(.*?)\'/s', $this->section, $giftCardRequest))->toBe(1);

    $decode = fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    $order = $decode($giftCard[1]);
    $coupon = [...$order, 'id' => 1045, 'number' => '1045', 'date_paid_gmt' => '2026-12-14T18:02:10', 'gift_cards' => []];
    $coupon['line_items'][0] = [...$coupon['line_items'][0], 'total' => '0.00', 'total_tax' => '0.00', 'taxes' => [['id' => 3, 'total' => '0.00'], ['id' => 4, 'total' => '0.00']]];

    expect(lineledgerSalesReceipt($coupon, $this->guideMap))->toEqual($decode($couponRequest[1]))
        ->and(lineledgerSalesReceipt($order, $this->guideMap))->toEqual($decode($giftCardRequest[1]));
});

it('gives the requests the guide prints for its refunds', function () {
    expect(preg_match('/```json\n(\{\n  "id": 1042,.*?)```/s', $this->section, $order))->toBe(1)
        ->and(preg_match('/```json\n(\{\n  "id": 1051,.*?)```/s', $this->section, $refund))->toBe(1)
        ->and(preg_match('/Idempotency-Key: refund-1051-1" \\\\\n  -d \'(.*?)\'/s', $this->section, $part))->toBe(1)
        ->and(preg_match('/Idempotency-Key: refund-1052-1" \\\\\n  -d \'(.*?)\'/s', $this->section, $whole))->toBe(1);

    $decode = fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    $guest = [...$this->order, 'id' => 1044, 'total' => '14.97'];
    $wholeRefund = ['id' => 1052, 'date_created_gmt' => '2026-12-14T19:05:00', 'amount' => '14.97', 'line_items' => [], 'shipping_lines' => [], 'fee_lines' => []];

    expect(lineledgerRefund($decode($order[1]), $decode($refund[1]), $this->guideMap))->toEqual($decode($part[1]))
        ->and(lineledgerRefund($guest, $wholeRefund, $this->guideMap))->toEqual($decode($whole[1]));
});

it('records what the customer paid, to the cent', function (array $order, int $lineCount) {
    $company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $owner = actAsCompanyOwner($company);
    ['plaintext' => $key] = CompanyApiKey::mint($company, 'Shop', $owner->id);

    $body = lineledgerSalesReceipt([...$this->order, ...$order], onlineStoreMap($company));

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
    'an order a coupon covered in full' => [[
        'total' => '0.00',
        'payment_method' => '',
        'transaction_id' => '',
        'line_items' => [['name' => 'Mug', 'quantity' => 2, 'subtotal' => '48.00', 'subtotal_tax' => '5.76', 'total' => '0.00', 'total_tax' => '0.00', 'taxes' => [['id' => 3, 'total' => '0.00'], ['id' => 4, 'total' => '0.00']]]],
    ], 1],
    'a free sample' => [[
        'total' => '0.00',
        'payment_method' => '',
        'transaction_id' => '',
        'line_items' => [['name' => 'Sticker', 'quantity' => 1, 'subtotal' => '0.00', 'subtotal_tax' => '0.00', 'total' => '0.00', 'total_tax' => '0.00', 'taxes' => []]],
    ], 1],
    'a gift card that covers the tax too' => [[
        'total' => '0.00',
        'payment_method' => '',
        'transaction_id' => '',
        'line_items' => [['name' => 'Mug', 'quantity' => 2, 'subtotal' => '48.00', 'subtotal_tax' => '5.76', 'total' => '48.00', 'total_tax' => '5.76', 'taxes' => [['id' => 3, 'total' => '2.40'], ['id' => 4, 'total' => '3.36']]]],
        'gift_cards' => [['id' => 20, 'code' => 'GIFT', 'amount' => 53.76]],
    ], 2],
    'two gift cards for part of an order whose prices include tax' => [[
        'total' => '3.48',
        'prices_include_tax' => true,
        'line_items' => [['name' => 'Coaster', 'quantity' => 3, 'subtotal' => '13.37', 'subtotal_tax' => '1.60', 'total' => '12.04', 'total_tax' => '1.44', 'taxes' => [['id' => 3, 'total' => '0.60'], ['id' => 4, 'total' => '0.84']]]],
        'gift_cards' => [['id' => 20, 'code' => 'GIFT', 'amount' => 7.5], ['id' => 21, 'code' => 'MORE', 'amount' => 2.5]],
    ], 3],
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

it('gives back what the shop refunded, to the cent', function (array $order, array $refund) {
    $company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $owner = actAsCompanyOwner($company);
    ['plaintext' => $key] = CompanyApiKey::mint($company, 'Shop', $owner->id);
    $map = onlineStoreMap($company);
    $order = [...$this->order, ...$order];
    $refund = ['id' => 70, 'date_created_gmt' => '2026-03-12T18:00:00', 'line_items' => [], 'shipping_lines' => [], 'fee_lines' => [], ...$refund];
    $headers = ['Authorization' => "Bearer {$key}"];

    $sale = $this->withHeaders($headers)->postJson('/api/v1/sales-receipts', lineledgerSalesReceipt($order, $map))->assertCreated()->json('data');

    $this->withHeaders($headers)->postJson("/api/v1/sales-receipts/{$sale['id']}/refund", lineledgerRefund($order, $refund, $map))
        ->assertCreated()
        ->assertJsonPath('data.credit_memo.total_cents', lineledgerCents($refund['amount']))
        ->assertJsonPath('data.receipt.amount_cents', -lineledgerCents($refund['amount']))
        ->assertJsonPath('data.receipt.receipt_date', '2026-03-12')
        ->assertJsonPath('data.receipt.metadata.woo_refund_id', '70');

    $this->withHeaders($headers)->getJson("/api/v1/sales-receipts/{$sale['id']}")
        ->assertJsonPath('data.refunded_cents', lineledgerCents($refund['amount']));
})->with([
    'one of three, where prices include tax and a coupon was used' => [
        ['total' => '13.48', 'prices_include_tax' => true, 'customer_id' => 25, 'line_items' => [['name' => 'Coaster', 'quantity' => 3, 'subtotal' => '13.37', 'subtotal_tax' => '1.60', 'total' => '12.04', 'total_tax' => '1.44', 'taxes' => [['id' => 3, 'total' => '0.60'], ['id' => 4, 'total' => '0.84']]]]],
        ['amount' => '4.49', 'line_items' => [['name' => 'Coaster', 'quantity' => -1, 'subtotal' => '-4.01', 'subtotal_tax' => '-0.48', 'total' => '-4.01', 'total_tax' => '-0.48', 'taxes' => [['id' => 3, 'total' => '-0.20'], ['id' => 4, 'total' => '-0.28']]]]],
    ],
    'the whole order of a guest, with no lines' => [
        ['total' => '22.40', 'line_items' => [['name' => 'Mug', 'quantity' => 1, 'subtotal' => '20.00', 'subtotal_tax' => '2.40', 'total' => '20.00', 'total_tax' => '2.40', 'taxes' => [['id' => 3, 'total' => '1.00'], ['id' => 4, 'total' => '1.40']]]]],
        ['amount' => '22.40'],
    ],
    'one of two, on an order a gift card paid part of' => [
        [
            'total' => '38.76',
            'line_items' => [['name' => 'Mug', 'quantity' => 2, 'subtotal' => '48.00', 'subtotal_tax' => '5.76', 'total' => '48.00', 'total_tax' => '5.76', 'taxes' => [['id' => 3, 'total' => '2.40'], ['id' => 4, 'total' => '3.36']]]],
            'gift_cards' => [['id' => 20, 'code' => 'GIFT', 'amount' => 15]],
        ],
        ['amount' => '26.88', 'line_items' => [['name' => 'Mug', 'quantity' => -1, 'subtotal' => '-24.00', 'subtotal_tax' => '-2.88', 'total' => '-24.00', 'total_tax' => '-2.88', 'taxes' => [['id' => 3, 'total' => '-1.20'], ['id' => 4, 'total' => '-1.68']]]]],
    ],
    'the goods, less a fee that had been taken off the order' => [
        [
            'total' => '31.40',
            'line_items' => [['name' => 'Mug', 'quantity' => 1, 'subtotal' => '24.00', 'subtotal_tax' => '2.88', 'total' => '24.00', 'total_tax' => '2.88', 'taxes' => [['id' => 3, 'total' => '1.20'], ['id' => 4, 'total' => '1.68']]]],
            'shipping_lines' => [['method_title' => 'Courier', 'total' => '6.76', 'total_tax' => '0.00', 'taxes' => []]],
            'fee_lines' => [['name' => 'Loyalty', 'total' => '-2.00', 'total_tax' => '-0.24', 'taxes' => [['id' => 3, 'total' => '-0.10'], ['id' => 4, 'total' => '-0.14']]]],
        ],
        [
            'amount' => '24.64',
            'line_items' => [['name' => 'Mug', 'quantity' => -1, 'subtotal' => '-24.00', 'subtotal_tax' => '-2.88', 'total' => '-24.00', 'total_tax' => '-2.88', 'taxes' => [['id' => 3, 'total' => '-1.20'], ['id' => 4, 'total' => '-1.68']]]],
            'fee_lines' => [['name' => 'Loyalty', 'total' => '2.00', 'total_tax' => '0.24', 'taxes' => [['id' => 3, 'total' => '0.10'], ['id' => 4, 'total' => '0.14']]]],
        ],
    ],
    'part of a price and the shipping, with nothing sent back' => [
        [
            'total' => '29.12',
            'line_items' => [['name' => 'Mug', 'quantity' => 1, 'subtotal' => '20.00', 'subtotal_tax' => '2.40', 'total' => '20.00', 'total_tax' => '2.40', 'taxes' => [['id' => 3, 'total' => '1.00'], ['id' => 4, 'total' => '1.40']]]],
            'shipping_lines' => [['method_title' => 'Courier', 'total' => '6.00', 'total_tax' => '0.72', 'taxes' => [['id' => 3, 'total' => '0.30'], ['id' => 4, 'total' => '0.42']]]],
        ],
        [
            'amount' => '12.32',
            'line_items' => [['name' => 'Mug', 'quantity' => 0, 'subtotal' => '-5.00', 'subtotal_tax' => '-0.60', 'total' => '-5.00', 'total_tax' => '-0.60', 'taxes' => [['id' => 3, 'total' => '-0.25'], ['id' => 4, 'total' => '-0.35']]]],
            'shipping_lines' => [['method_title' => 'Courier', 'total' => '-6.00', 'total_tax' => '-0.72', 'taxes' => [['id' => 3, 'total' => '-0.30', 'subtotal' => ''], ['id' => 4, 'total' => '-0.42', 'subtotal' => '']]]],
        ],
    ],
]);

it('never gives back a gift card because the shop refunded the rest of the order', function () {
    // 53.76, of which a gift card paid 15.00 and a card the 38.76 that is refunded.
    $order = [...$this->order, 'total' => '38.76', 'gift_cards' => [['id' => 20, 'code' => 'GIFT', 'amount' => 15]]];
    $mugs = ['name' => 'Mug', 'quantity' => -2, 'subtotal' => '-48.00', 'subtotal_tax' => '-5.76', 'total' => '-48.00', 'total_tax' => '-5.76', 'taxes' => [['id' => 3, 'total' => '-2.40'], ['id' => 4, 'total' => '-3.36']]];
    $refund = ['id' => 70, 'date_created_gmt' => '2026-03-12T18:00:00', 'amount' => '38.76', 'line_items' => [], 'shipping_lines' => [], 'fee_lines' => []];

    expect(fn () => lineledgerRefund($order, $refund, $this->guideMap))
        ->toThrow(RuntimeException::class, 'Refund 70 is an amount with no lines.')
        ->and(fn () => lineledgerRefund($order, [...$refund, 'line_items' => [$mugs]], $this->guideMap))
        ->toThrow(RuntimeException::class, 'cents away from its total.');
});

it('stops at a refund that does not say what it was for', function () {
    $refund = ['id' => 70, 'date_created_gmt' => '2026-03-12T18:00:00', 'amount' => '5.00', 'line_items' => [], 'shipping_lines' => [], 'fee_lines' => []];

    expect(fn () => lineledgerRefund([...$this->order, 'total' => '22.40'], $refund, $this->guideMap))
        ->toThrow(RuntimeException::class, 'Refund 70 is an amount with no lines.');
});
