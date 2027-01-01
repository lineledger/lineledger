<?php

use App\Actions\Banking\SaveDeposit;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\Deposit;
use App\Models\Location;
use App\Services\Posting\DepositPoster;

/*
 * A deposit line's class and location reach the ledger, where the reports that
 * split by them read (#554).
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['features_classes' => true]);
    $this->actingAs(actAsCompanyOwner($this->company));
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->fees = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->class = Classification::create(['name' => 'Project A', 'is_active' => true]);
    $this->location = Location::create(['name' => 'Main hall', 'is_active' => true]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('posts a deposit line\'s class and location, and none on the bank side', function () {
    $lines = fn (?int $classId, ?int $locationId): array => [
        ['account_id' => $this->income->id, 'amount_cents' => 10000, 'description' => 'Ticket sales', 'class_id' => $classId, 'location_id' => $locationId],
        ['account_id' => $this->fees->id, 'amount_cents' => -300, 'description' => 'Card fee', 'class_id' => $classId, 'location_id' => null],
    ];
    $header = ['bank_account_id' => $this->bank->id, 'deposit_date' => '2026-06-10'];
    $tags = fn (Deposit $deposit): array => $deposit->fresh()->journalEntry->lines()->orderBy('line_order')->get()->map(fn ($l): array => [$l->account_id, $l->class_id, $l->location_id])->all();

    $deposit = app(SaveDeposit::class)->handle([...$header, 'lines' => $lines($this->class->id, $this->location->id)]);
    app(DepositPoster::class)->post($deposit);

    expect($tags($deposit))->toBe([
        [$this->bank->id, null, null],
        [$this->income->id, $this->class->id, $this->location->id],
        [$this->fees->id, $this->class->id, null],
    ]);

    // An edit rebuilds the entry's lines with the new ones.
    $deposit->lines()->update(['class_id' => null, 'location_id' => $this->location->id]);
    app(DepositPoster::class)->repost($deposit->fresh());

    expect($tags($deposit))->toBe([
        [$this->bank->id, null, null],
        [$this->income->id, null, $this->location->id],
        [$this->fees->id, null, $this->location->id],
    ]);
});
