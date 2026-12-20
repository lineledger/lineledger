<?php

use App\Enums\Country;
use App\Services\Migration\Csv\CsvDates;

it('reads a date that can only mean one day', function (string $written, ?string $expected) {
    $dates = new CsvDates(Country::Canada, [$written]);

    expect($dates->read($written)?->toDateString())->toBe($expected)
        ->and($dates->warnings())->toBe([]);
})->with([
    'year first' => ['2026-03-05', '2026-03-05'],
    'year first, slashes' => ['2026/3/5', '2026-03-05'],
    'year first, no separators' => ['20260305', '2026-03-05'],
    'year first with a time' => ['2026-03-05 00:00:00', '2026-03-05'],
    'ISO 8601' => ['2026-03-05T00:00:00Z', '2026-03-05'],
    'month first, day over 12' => ['3/25/2026', '2026-03-25'],
    'month first with a time' => ['3/25/2026 12:00:00 AM', '2026-03-25'],
    'month first, short year' => ['03/25/26', '2026-03-25'],
    'day first, day over 12' => ['25/03/2026', '2026-03-25'],
    'same day and month' => ['05/05/2026', '2026-05-05'],
    'month in letters' => ['5-Mar-26', '2026-03-05'],
    'month in full' => ['March 5, 2026', '2026-03-05'],
    'no such day' => ['2026-02-30', null],
    'no such day, slashes' => ['2/30/2026', null],
    'no such month' => ['2026-13-05', null],
    'no such month, slashes' => ['13/14/2026', null],
    'a short year that may come first' => ['24/05/03', null],
    'a spreadsheet serial number' => ['46086', null],
    'words' => ['next tuesday', null],
    'blank' => ['', null],
]);

it('lets the other dates in the file settle day or month first', function () {
    $dayFirst = new CsvDates(Country::Canada, ['05/03/2026', null, '25/03/2026']);
    $monthFirst = new CsvDates(Country::UnitedKingdom, ['05/03/2026', '2026-01-31', '03/25/2026']);

    expect($dayFirst->read('05/03/2026')->toDateString())->toBe('2026-03-05')
        ->and($dayFirst->warnings())->toBe([])
        ->and($monthFirst->read('05/03/2026')->toDateString())->toBe('2026-05-03')
        ->and($monthFirst->warnings())->toBe([]);
});

it('refuses a date that does not fit the order of the rest of the file', function () {
    $dates = new CsvDates(Country::Canada, ['03/25/2026', '25/04/2026']);

    expect($dates->read('03/25/2026')->toDateString())->toBe('2026-03-25')
        ->and($dates->read('25/04/2026'))->toBeNull();
});

it('reads a date nothing settles the way the country writes dates, and says so', function () {
    $canada = new CsvDates(Country::Canada, ['05/03/2026', '01/02/2026']);
    $unitedKingdom = new CsvDates(Country::UnitedKingdom, ['05/03/2026']);

    expect($canada->read('05/03/2026')->toDateString())->toBe('2026-05-03')
        ->and($canada->read('01/02/2026')->toDateString())->toBe('2026-01-02')
        ->and($canada->warnings())->toBe(['Dates such as 05/03/2026 can be read two ways. They were read month first: May 3, 2026. If that is wrong, write the dates as YYYY-MM-DD and upload the file again.'])
        ->and($unitedKingdom->read('05/03/2026')->toDateString())->toBe('2026-03-05')
        ->and($unitedKingdom->warnings()[0])->toContain('read day first: Mar 5, 2026');
});

it('stops looking at the first date that settles the order', function () {
    $seen = 0;
    $dates = new CsvDates(Country::Canada, (function () use (&$seen) {
        foreach (['01/02/2026', '01/15/2026', '01/16/2026'] as $date) {
            $seen++;
            yield $date;
        }
    })());

    $dates->read('2026-01-01');
    expect($seen)->toBe(0);

    $dates->read('01/02/2026');
    $dates->read('01/16/2026');
    expect($seen)->toBe(2);
});

it('writes a date out in the reader’s language', function () {
    $date = (new CsvDates(Country::Canada, []))->read('2026-03-05');

    expect(CsvDates::label($date))->toBe('Mar 5, 2026')
        ->and(CsvDates::label(null))->toBe('');

    app()->setLocale('fr');
    expect(CsvDates::label($date))->toBe('5 mars 2026');
});
