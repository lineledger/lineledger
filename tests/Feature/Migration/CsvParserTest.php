<?php

use App\Services\Migration\Csv\CsvParser;

function csvImportsFile(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'csv-imports-').'.csv';
    file_put_contents($path, $contents);

    return $path;
}

it('reads an amount however the spreadsheet wrote it', function (?string $written, ?int $cents) {
    expect(CsvParser::parseCents($written))->toBe($cents);
})->with([
    'plain' => ['1234.56', 123456],
    'whole' => ['1234', 123400],
    'one decimal' => ['1234.5', 123450],
    'comma thousands' => ['1,234.56', 123456],
    'decimal comma' => ['1234,56', 123456],
    'decimal comma, no thousands' => ['123,45', 12345],
    'decimal comma, point thousands' => ['1.234,56', 123456],
    'decimal comma, space thousands' => ['1 234,56', 123456],
    'non-breaking space' => ["1\u{00A0}234,56", 123456],
    'narrow non-breaking space' => ["1\u{202F}234,56", 123456],
    'millions' => ['1,234,567', 123456700],
    'millions with decimals' => ['1,234,567.89', 123456789],
    'millions with points' => ['1.234.567', 123456700],
    'millions with points and a comma' => ['1.234.567,89', 123456789],
    'brackets' => ['(1,234.56)', -123456],
    'minus in front' => ['-1,234.56', -123456],
    'minus behind' => ['1,234.56-', -123456],
    'typographic minus' => ["\u{2212}5.00", -500],
    'plus' => ['+5.00', 500],
    'dollars' => ['$1,234.56', 123456],
    'pounds' => ['£1,234.56', 123456],
    'dollars behind' => ['1 234,56 $', 123456],
    'negative dollars' => ['-$5.00', -500],
    'accounting format' => [' $(1,234.56)', -123456],
    'zero in an accounting format' => [' $-   ', 0],
    'a lone dash' => ['-', 0],
    'cents only' => ['.05', 5],
    'cents only, decimal comma' => ['0,05', 5],
    'half a cent up' => ['1.005', 101],
    'half a cent down' => ['-1.005', -101],
    'a comma that cannot group' => ['1234,567', 123457],
    'ambiguous, read as English' => ['1,234', 123400],
    'ambiguous the other way, read as English' => ['1.234', 123],
    'blank' => ['', null],
    'missing' => [null, null],
    'words' => ['abc', null],
    'groups of two' => ['12,34.56', null],
    'a gap' => ['12 34', null],
    'two signs' => ['(-5.00)', null],
    'half a bracket' => ['(5.00', null],
    'scientific notation' => ['1.2E+06', null],
    'a column too narrow' => ['#####', null],
    'a percentage' => ['10%', null],
    'a credit marker' => ['5.00 CR', null],
    'too long for a number' => ['999999999999999999', null],
]);

it('reads a figure that could mean two things the way the rest of the file is written', function () {
    expect(CsvParser::decimalMark(['1,234', '1234,56', null, '9']))->toBe(',')
        ->and(CsvParser::decimalMark(['1,234', '1,234.56']))->toBe('.')
        ->and(CsvParser::decimalMark(['1,234', '2,500,000']))->toBe('.')
        ->and(CsvParser::decimalMark(['1.234', '2.500.000']))->toBe(',')
        // Nothing settles it, or both are there: English.
        ->and(CsvParser::decimalMark(['1,234', '', 'abc']))->toBe('.')
        ->and(CsvParser::decimalMark(['12,50', '12.50']))->toBe('.');

    expect(CsvParser::parseCents('1,234', ','))->toBe(123)
        ->and(CsvParser::parseCents('1.234', ','))->toBe(123400)
        ->and(CsvParser::parseCents('1234,56', '.'))->toBe(123456)
        ->and(CsvParser::parseCents('1,234.56', ','))->toBe(123456);
});

it('reads a quantity as an exact decimal', function (string $written, string $mark, ?string $expected) {
    expect(CsvParser::parseDecimal($written, 4, $mark))->toBe($expected);
})->with([
    'thousands' => ['1,200', '.', '1200.0000'],
    'decimal comma' => ['2,5', '.', '2.5000'],
    'in a decimal-comma file' => ['1,200', ',', '1.2000'],
    'below one' => ['0.0625', '.', '0.0625'],
    'negative' => ['-0.5', '.', '-0.5000'],
    'more decimals than kept' => ['0.33335', '.', '0.3334'],
    'a unit' => ['12 boxes', '.', null],
]);

it('reads amounts without floating point', function () {
    expect(file_get_contents(app_path('Services/Migration/Csv/CsvParser.php')))
        ->not->toMatch('/\(float\)|floatval|\bround\(/');
});

it('tells a cell it could not read from a blank one', function () {
    $row = ['debit' => null, 'credit' => '12x'];

    expect(CsvParser::unreadable($row, ['debit' => null, 'credit' => null]))->toBe("Could not read credit '12x' as a number.")
        ->and(CsvParser::unreadable($row, ['debit' => null, 'credit' => 1200]))->toBeNull()
        ->and(CsvParser::unreadable(['debit' => null], ['debit' => null]))->toBeNull();
});

it('finds the first column of a file with a byte-order mark, quoted or not', function (string $header) {
    $rows = (new CsvParser)->parse(csvImportsFile("\u{FEFF}{$header}\nCafé,5\n"), ['name']);

    expect($rows)->toBe([['name' => 'Café', 'balance' => '5']]);
})->with(['name,balance', '"name","balance"']);

it('converts a Windows-1252 file to UTF-8', function () {
    $csv = mb_convert_encoding("name,balance\nCafé Montréal — Œuvres,5\n", 'Windows-1252', 'UTF-8');

    expect((new CsvParser)->parse(csvImportsFile($csv), ['name'])[0]['name'])->toBe('Café Montréal — Œuvres');
});

it('keys rows by their place in the file, blank rows included', function () {
    $rows = (new CsvParser)->parse(csvImportsFile("name\nA\n\n,\nB\n"), ['name']);

    // Row 2 and row 5 of the spreadsheet: the key plus two.
    expect(array_keys($rows))->toBe([0, 3]);
});

it('takes a cell with nothing but a non-breaking space for blank', function () {
    $path = tempnam(sys_get_temp_dir(), 'csv');
    file_put_contents($path, "name,amount\nA,\u{00A0}\nB,\u{202F}5\u{00A0}\n\u{00A0},\u{00A0}\n");

    $rows = (new CsvParser)->parse($path, ['name', 'amount']);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['amount'])->toBeNull()
        ->and(CsvParser::unreadable($rows[0], ['amount' => CsvParser::parseCents($rows[0]['amount'])]))->toBeNull()
        ->and(CsvParser::parseCents($rows[1]['amount']))->toBe(500);
});
