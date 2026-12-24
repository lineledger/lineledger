<?php

/**
 * A sentence that ends in a name ending in a period ("Demo Company Inc.")
 * closes with that period, in every translated string: see SentenceTranslator.
 */

use App\Models\Company;
use App\Notifications\Portal\PortalLoginLinkNotification;
use App\Support\Translation\SentenceTranslator;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

it('writes one period after a name', function (string $locale, string $name, string $expected) {
    app()->setLocale($locale);

    expect(__('If you change your mind, please contact :company.', ['company' => $name]))->toBe($expected);
})->with([
    ['en', 'Demo Company Inc.', 'If you change your mind, please contact Demo Company Inc.'],
    ['en', 'Maple Ltd.', 'If you change your mind, please contact Maple Ltd.'],
    ['en', 'Maple Books', 'If you change your mind, please contact Maple Books.'],
    ['fr', 'Demo Company Inc.', 'Si vous changez d’avis, veuillez communiquer avec Demo Company Inc.'],
    ['fr', 'Érable Ltée', 'Si vous changez d’avis, veuillez communiquer avec Érable Ltée.'],
    ['fr', 'Érable Ltée.', 'Si vous changez d’avis, veuillez communiquer avec Érable Ltée.'],
]);

it('writes one period inside a longer text', function (string $locale, string $expected) {
    app()->setLocale($locale);

    expect(__('Manage API keys for :company. Keys authenticate the /api/v1 REST API; scope each key to the domains it needs.', ['company' => 'Maple Ltd.']))
        ->toStartWith($expected);
})->with([
    ['en', 'Manage API keys for Maple Ltd. Keys authenticate'],
    ['fr', 'Gérez les clés API de Maple Ltd. Les clés authentifient'],
]);

it('drops only a period that ends the sentence', function (string $line, array $replace, string $expected) {
    expect(__($line, $replace))->toBe($expected);
})->with([
    'mid-sentence' => [':name is here.', ['name' => 'Maple Ltd.'], 'Maple Ltd. is here.'],
    'ellipsis' => ['Loading :name...', ['name' => 'Maple Ltd.'], 'Loading Maple Ltd....'],
    'dotted name' => ['See :host.example', ['host' => 'a.'], 'See a..example'],
    'capitalized placeholder' => ['Ask :Name.', ['name' => 'maple ltd.'], 'Ask Maple ltd.'],
    'another placeholder that starts the same' => ['Ask :names.', ['name' => 'Ltd.', 'names' => 'Ann, Bo'], 'Ask Ann, Bo.'],
    'quoted' => ['Deleted “:name”.', ['name' => 'Maple Ltd.'], 'Deleted “Maple Ltd.”.'],
    'HTML' => ['Ask :name.', ['name' => new HtmlString('<strong>Maple Ltd.</strong>')], 'Ask <strong>Maple Ltd.</strong>'],
    'number and null' => ['Paid :count of :total.', ['count' => 1, 'total' => null], 'Paid 1 of .'],
]);

it('does the same for a counted sentence', function () {
    expect(trans_choice('One file for :name.|:count files for :name.', 2, ['name' => 'Maple Ltd.']))->toBe('2 files for Maple Ltd.');
});

it('still escapes a name in Blade', function () {
    expect(Blade::render("{{ __('Ask :name.', ['name' => '<b>Ann & Bo</b> Inc.']) }}"))->toBe('Ask &lt;b&gt;Ann &amp; Bo&lt;/b&gt; Inc.');
});

it('is the translator the app uses, with its locale and fallback kept', function () {
    expect(app('translator'))->toBeInstanceOf(SentenceTranslator::class)
        ->and(app('translator')->getFallback())->toBe(config('app.fallback_locale'))
        ->and(__('validation.required', ['attribute' => 'name']))->toContain('name');
});

it('writes one period in the portal emails', function (string $locale) {
    app()->setLocale($locale);
    $company = Company::factory()->create(['name' => 'Demo Company Inc.', 'brand_name' => null]);

    $login = (new PortalLoginLinkNotification('https://example.test/x', $company, 15))->toMail(new stdClass);
    $changed = (string) app(Markdown::class)->render('emails.portal-email-changed', ['companyName' => 'Demo Company Inc.']);

    expect(implode(' ', $login->introLines))->toContain('Demo Company Inc.')->not->toContain('Inc..')
        ->and($changed)->toContain('Demo Company Inc.')->not->toContain('Inc..');
})->with(['en', 'fr']);
