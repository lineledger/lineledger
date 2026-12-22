<?php

declare(strict_types=1);

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Models\Company;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\FrankfurterProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/** What config/services.php makes of EXCHANGE_RATE_DRIVER; null leaves it unset. */
function exchangeRateDriverFromEnv(?string $value): mixed
{
    $before = [$_ENV['EXCHANGE_RATE_DRIVER'] ?? null, $_SERVER['EXCHANGE_RATE_DRIVER'] ?? null];
    unset($_ENV['EXCHANGE_RATE_DRIVER'], $_SERVER['EXCHANGE_RATE_DRIVER']);

    if ($value !== null) {
        $_ENV['EXCHANGE_RATE_DRIVER'] = $_SERVER['EXCHANGE_RATE_DRIVER'] = $value;
    }

    try {
        return (require config_path('services.php'))['exchange_rates']['driver'];
    } finally {
        unset($_ENV['EXCHANGE_RATE_DRIVER'], $_SERVER['EXCHANGE_RATE_DRIVER']);

        if ($before[0] !== null) {
            $_ENV['EXCHANGE_RATE_DRIVER'] = $before[0];
        }

        if ($before[1] !== null) {
            $_SERVER['EXCHANGE_RATE_DRIVER'] = $before[1];
        }
    }
}

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('turns fetching off, with no request and no false alarm', function (string $value) {
    config()->set('services.exchange_rates.driver', exchangeRateDriverFromEnv($value));
    Http::fake();
    Notification::fake();

    $company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $company);
    app(EnableCompanyCurrency::class)->handle($company, 'USD');

    expect(app(ExchangeRateProvider::class))->toBeInstanceOf(NullExchangeRateProvider::class);

    expect(Artisan::call('rates:fetch'))->toBe(0)
        ->and(Artisan::output())->toContain('turned off');
    expect(Artisan::call('rates:health'))->toBe(0)
        ->and(Artisan::output())->toContain('turned off');

    $this->getJson('/health/fx')
        ->assertOk()
        ->assertJson(['status' => 'ok', 'healthy' => true, 'expected_pairs' => 0]);

    Http::assertNothingSent();
    Notification::assertNothingSent();
    expect(ExchangeRate::query()->count())->toBe(0);
})->with(['null', 'NULL', '(null)', 'none', 'None', 'empty' => '', '(empty)']);

it('keeps fetching from Frankfurter when the variable is unset or names it', function (?string $value) {
    config()->set('services.exchange_rates.driver', exchangeRateDriverFromEnv($value));

    expect(config('services.exchange_rates.driver'))->toBe('frankfurter')
        ->and(app(ExchangeRateProvider::class))->toBeInstanceOf(FrankfurterProvider::class);
})->with(['unset' => null, 'frankfurter']);
