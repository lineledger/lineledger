<?php

use App\Enums\AccountSubtype;
use App\Enums\StatementLineMatchStatus;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Services\Banking\TransferPairMatcher;

/*
 * The transfers suggested in For Review: money out of one account and the same
 * amount into another a few days apart, paired closest dates first, with no
 * line in two pairs.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->card = Account::query()->where('subtype', AccountSubtype::CreditCard->value)->orderBy('code')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

function transferPairLine(Account $account, int $cents, string $date): BankStatementLine
{
    return BankStatementLine::factory()->create([
        'bank_statement_import_id' => BankStatementImport::factory()->create(['account_id' => $account->id])->id,
        'account_id' => $account->id, 'txn_date' => $date, 'amount_cents' => $cents,
        'match_status' => StatementLineMatchStatus::Unmatched->value,
    ]);
}

it('pairs a card payment with the withdrawal of the same day, not an older one of the same amount', function () {
    $utilities = transferPairLine($this->bank, -20000, '2026-06-01');
    $payment = transferPairLine($this->bank, -20000, '2026-06-04');
    $received = transferPairLine($this->card, 20000, '2026-06-04');

    $pairs = app(TransferPairMatcher::class)->candidates($this->company);

    expect($pairs)->toHaveCount(1)
        ->and($pairs[0]['out']->id)->toBe($payment->id)
        ->and($pairs[0]['in']->id)->toBe($received->id)
        ->and($pairs[0]['days'])->toBe(0)
        ->and($utilities->fresh()->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});

it('uses each line in one pair only, and lists the pairs by date', function () {
    $first = transferPairLine($this->bank, -20000, '2026-06-01');
    $second = transferPairLine($this->bank, -20000, '2026-06-04');
    $third = transferPairLine($this->bank, -20000, '2026-06-05');
    $early = transferPairLine($this->card, 20000, '2026-06-02');
    $late = transferPairLine($this->card, 20000, '2026-06-04');

    $pairs = app(TransferPairMatcher::class)->candidates($this->company);

    expect($pairs->map(fn (array $pair): array => [$pair['out']->id, $pair['in']->id, $pair['days']])->all())
        ->toBe([[$first->id, $early->id, 1], [$second->id, $late->id, 0]])
        ->and($pairs->pluck('out.id'))->not->toContain($third->id);
});
