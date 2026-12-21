<?php

use App\Support\Money;

/*
 * A form field is filled with a plain amount, 1234.56, never with the amount as
 * the app displays it (CA$1,234.56, or 1 234,56 $ in French): the form can't read
 * that back. Saved amounts were lost to it, and saves refused until the amount was
 * typed again. Use Money::toDecimalString().
 *
 * This reads the PHP of every page and Livewire trait for a displayed amount put
 * into a property of the component.
 */

/**
 * Where a component's property is given a displayed amount, and wherever Money is
 * cast to a string at all (which gives the displayed amount).
 *
 * @return list<string> the offending code, shortened
 */
function editableAmountStateOffenders(string $php): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($php),
        fn (PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
    ));
    $text = fn (int $at): string => $tokens[$at]->text ?? '';

    // The code from one token up to the one, outside any bracket opened since, that ends it.
    $until = function (int $from, array $stops) use ($tokens, $text): array {
        for ($at = $from, $depth = 0; $at < count($tokens); $at++) {
            $closes = in_array($text($at), [')', ']', '}'], true);

            if ($depth === 0 && ($closes || in_array($text($at), $stops, true))) {
                break;
            }

            $depth += $closes ? -1 : (int) in_array($text($at), ['(', '[', '{', '${'], true);
        }

        return [implode(' ', array_column(array_slice($tokens, $from, $at - $from), 'text')), $at];
    };

    $money = '\\\\?(App\\\\Support\\\\)?Money ::';
    $displayed = ["{$money}.*-> format \(", "strval \( {$money}"];

    // The component's own formatters: a method that returns a displayed amount.
    foreach ($tokens as $at => $token) {
        if ($token->is(T_FUNCTION) && ($tokens[$at + 1] ?? null)?->is(T_STRING)) {
            [, $body] = $until($at, ['{', ';']);

            if (preg_match("/return [^;]*{$displayed[0]}/s", $until($body + 1, [])[0]) === 1) {
                $displayed[] = '\$this -> '.$text($at + 1).' \(';
            }
        }
    }

    $offenders = [];

    foreach ($tokens as $at => $token) {
        if ($token->is(T_STRING_CAST)) {
            [$code] = $until($at, [';', ',', '?', ':', '.']);
            $pattern = "/^\(string\) (\( )*{$money}(?!.*-> (cents|toDecimalString))/s";
        } elseif ($text($at) === '$this' && $text($at + 1) === '->') {
            // $this->amount = …; $this->rows[$i]['amount'] = …; $this->amount ??= …;
            for ($next = $at + 3; $text($next) === '['; $next++) {
                [, $next] = $until($next + 1, []);
            }

            if (! in_array($text($next), ['=', '??=', '.='], true)) {
                continue;
            }

            [$code] = $until($at, [';']);
            $pattern = '/'.implode('|', $displayed).'/s';
        } else {
            continue;
        }

        if (preg_match($pattern, $code) === 1) {
            $offenders[] = mb_strimwidth($code, 0, 160, '…');
        }
    }

    return $offenders;
}

it('never fills an editable field with a displayed amount', function () {
    $files = collect([
        ...File::allFiles(resource_path('views')),
        ...File::allFiles(app_path('Livewire')),
    ])->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'php');

    $components = 0;
    $offenders = [];

    foreach ($files as $file) {
        $contents = file_get_contents($file->getPathname());

        if (str_ends_with($file->getFilename(), '.blade.php')) {
            // The component's class is the PHP block that opens the file.
            if (! str_starts_with(ltrim($contents), '<?php') || ! str_contains($contents, 'extends Component')) {
                continue;
            }

            $contents = substr($contents, 0, strpos($contents, '?>') ?: null);
        }

        $components++;

        foreach (editableAmountStateOffenders($contents) as $offender) {
            $offenders[] = $file->getRelativePathname().': '.$offender;
        }
    }

    expect($components)->toBeGreaterThan(300)
        ->and($offenders)->toBe([], 'Fill the field with Money::…->toDecimalString(), which the form can read back:'.PHP_EOL.implode(PHP_EOL, $offenders));
});

it('finds each way of filling a field with a displayed amount', function (string $line) {
    $component = <<<PHP
    <?php
    new class extends Component {
        public string \$amount = '';
        public array \$rows = [];
        public function mount(): void { {$line} }
        public function money(int \$cents): string { return Money::fromCents(\$cents)->format(); }
    };
    PHP;

    expect(editableAmountStateOffenders($component))->not->toBe([]);
})->with([
    'a cast' => ['$this->amount = (string) Money::fromCents($cents);'],
    'a cast in a condition' => ["\$this->amount = \$cents ? (string) Money::fromCents(\$cents) : '';"],
    'a cast kept in a variable first' => ['$amount = (string) Money::fromCents($cents); $this->amount = $amount;'],
    'a fully qualified cast' => ['$this->amount = (string) \App\Support\Money::fromCents($cents);'],
    'strval()' => ['$this->amount = strval(Money::fromCents($cents));'],
    'format()' => ['$this->amount = Money::fromCents($cents, $currency)->format();'],
    'format() in another language' => ["\$this->amount = Money::fromCents(\$cents)->format('fr');"],
    'a row of a table' => ["\$this->rows[\$i]['amount'] = Money::fromCents(\$cents)->format();"],
    'rows built in a loop' => ["\$this->rows = \$lines->map(fn (\$l) => ['amount' => Money::fromCents(\$l->cents)->format()])->all();"],
    'the component\'s own formatter' => ['$this->amount = $this->money($cents);'],
]);

it('allows plain amounts, and displayed ones outside the fields', function (string $line) {
    $component = <<<PHP
    <?php
    new class extends Component {
        public string \$amount = '';
        public function mount(): void { {$line} }
        public function money(int \$cents): string { return Money::fromCents(\$cents)->format(); }
    };
    PHP;

    expect(editableAmountStateOffenders($component))->toBe([]);
})->with([
    'a plain amount' => ["\$this->amount = \$cents ? Money::fromCents(\$cents)->toDecimalString() : '';"],
    'a number format' => ["\$this->amount = number_format(\$cents / 100, 2, '.', '');"],
    'a date' => ["\$this->date = \$record->date->format('Y-m-d');"],
    'the cents' => ["\$this->amount = (string) Money::fromString('5')->cents;"],
    'a message' => ["Flux::toast(text: __('Paid :amount', ['amount' => Money::fromCents(\$cents)->format()]));"],
    'the component\'s own formatter in a message' => ["\$this->addError('amount', \$this->money(\$cents));"],
]);

it('reads back every plain amount, whatever the language', function (int $cents, string $locale) {
    app()->setLocale($locale);

    expect(Money::fromString(Money::fromCents($cents)->toDecimalString())->cents)->toBe($cents);
})->with([0, 5, 5000, 123456, -123456, 100000000])->with(['en', 'fr']);
