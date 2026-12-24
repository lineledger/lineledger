<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Models\Company;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\ExchangeRateService;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Support\Access\Grant;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The exchange rate list on Settings → Currencies: one scrolling box, one row
 * per date with a column per foreign currency, about three months to start
 * with and older days on request, and every manual rate of the organization
 * still listed so it can be removed.
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $this->owner = actAsCompanyOwner($this->company);

    // Fetched rates, shared by every organization, one a day counting back from 2025-06-30.
    $this->fetchDays = function (string $base, int $days, string $quote = 'CAD'): void {
        foreach (range(0, $days - 1) as $day) {
            ExchangeRate::create([
                'company_id' => null, 'base_code' => $base, 'quote_code' => $quote,
                'rate' => '1.'.str_pad((string) $day, 4, '0', STR_PAD_LEFT),
                'rate_date' => CarbonImmutable::parse('2025-06-30')->subDays($day)->toDateString(),
                'source' => ExchangeRate::SOURCE_API,
            ]);
        }
    };

    $this->page = fn () => Livewire::actingAs($this->owner)
        ->test('pages::settings.currencies', ['company' => $this->company]);

    $this->rows = fn ($page): int => substr_count($page->html(), 'data-test="rate-row"');
});

it('lists the rates in one scrolling box, one row per date with a column per currency', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');

    ($this->fetchDays)('USD', 40);
    ($this->fetchDays)('EUR', 40);

    $page = ($this->page)();
    $html = $page->html();

    // 80 rates, more than the 25 the list used to stop at, in 40 rows.
    expect(($this->rows)($page))->toBe(40)
        ->and($html)->toMatch('/<div[^>]*class="[^"]*max-h-80 overflow-auto[^"]*"[^>]*data-test="exchange-rate-list"/')
        ->and($html)->toContain('<th scope="col"')
        ->and($html)->not->toContain('data-test="show-older-rates"');

    // Newest first, down to the oldest day.
    expect(strpos($html, '2025-06-30'))->toBeLessThan(strpos($html, '2025-05-22'));

    $page->assertSeeHtml('title="'.e(Currency::name('EUR')).'">EUR</th>')
        ->assertSeeHtml('title="'.e(Currency::name('USD')).'">USD</th>')
        ->assertSee('1.0039');
});

it('leaves out rates for currencies the organization does not use', function () {
    ($this->fetchDays)('USD', 3);

    // Fetched for other organizations: a currency this one hasn't enabled, and another home currency.
    ExchangeRate::create(['company_id' => null, 'base_code' => 'GBP', 'quote_code' => 'CAD', 'rate' => '1.8765', 'rate_date' => '2025-06-30', 'source' => ExchangeRate::SOURCE_API]);
    ExchangeRate::create(['company_id' => null, 'base_code' => 'USD', 'quote_code' => 'EUR', 'rate' => '0.9123', 'rate_date' => '2025-06-30', 'source' => ExchangeRate::SOURCE_API]);

    $page = ($this->page)()->assertSee('1.0002')->assertDontSee('1.8765')->assertDontSee('0.9123');

    expect(($this->rows)($page))->toBe(3);
});

it('reaches older days with Show older rates', function () {
    ($this->fetchDays)('USD', 100);

    // The newest 90 dates; the ten before them wait for the button.
    $page = ($this->page)()
        ->assertSee('2025-04-02')
        ->assertDontSee('2025-04-01')
        ->assertDontSee('2025-03-23')
        ->assertSeeHtml('data-test="show-older-rates"');

    expect(($this->rows)($page))->toBe(90);

    $page->call('showOlderRates')
        ->assertSee('2025-04-01')
        ->assertSee('2025-03-23')
        ->assertDontSeeHtml('data-test="show-older-rates"');

    expect(($this->rows)($page))->toBe(100);
});

it('marks a manual rate beside the fetched one for the same day', function () {
    ($this->fetchDays)('USD', 3);
    app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.3333', CarbonImmutable::parse('2025-06-29'));

    $page = ($this->page)()->assertSee('1.3333')->assertSee('1.0001')->assertSee('Manual')->assertSee('Automatic');

    expect(($this->rows)($page))->toBe(3)
        ->and(substr_count($page->html(), 'data-test="remove-rate-button"'))->toBe(1);
});

it('keeps a manual rate from before the listed dates, and it can still be removed', function () {
    ($this->fetchDays)('USD', 100);
    $manual = app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.3333', CarbonImmutable::parse('2024-09-01'));

    $page = ($this->page)()
        ->assertSeeHtml('data-test="earlier-manual-rates"')
        ->assertSee('Older manual rates')
        ->assertSee('2024-09-01')
        ->assertSee('1.3333')
        // The ten fetched days between the list and the manual rate are still behind the button.
        ->assertDontSee('2025-04-01')
        ->assertSeeHtml('data-test="show-older-rates"');

    expect(substr_count($page->html(), 'data-test="remove-rate-button"'))->toBe(1);

    $page->call('deleteRate', $manual->id)
        ->assertHasNoErrors()
        ->assertDontSee('2024-09-01')
        ->assertDontSeeHtml('data-test="earlier-manual-rates"')
        ->assertDontSeeHtml('data-test="remove-rate-button"');

    expect(ExchangeRate::query()->whereKey($manual->id)->exists())->toBeFalse();
});

it('keeps listing a manual rate in a currency the organization no longer has', function () {
    // A restored backup can hold one; it stays listed so it can be removed.
    $manual = app(ExchangeRateService::class)->setManualRate($this->company, 'JPY', '0.0091', CarbonImmutable::parse('2025-06-30'));

    $page = ($this->page)()->assertSeeHtml('>JPY</th>')->assertSee('0.0091');

    expect(substr_count($page->html(), 'data-test="remove-rate-button"'))->toBe(1);

    $page->call('deleteRate', $manual->id)->assertDontSeeHtml('>JPY</th>');
});

it('lets someone who can only view settings see older rates, but not the browser widen the list', function () {
    ($this->fetchDays)('USD', 100);
    $viewer = grantedMember($this->company, [Activity::Preferences->value => Grant::partial(PermissionAction::View)]);

    $page = Livewire::actingAs($viewer)
        ->test('pages::settings.currencies', ['company' => $this->company])
        ->call('showOlderRates')
        ->assertOk()
        ->assertSee('2025-03-23');

    expect(($this->rows)($page))->toBe(100)
        ->and(fn () => $page->set('rateDates', 100_000))->toThrow(CannotUpdateLockedPropertyException::class);
});
