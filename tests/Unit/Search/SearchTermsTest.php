<?php

use App\Support\Search\SearchTerms;
use App\Support\Search\SearchToken;

it('splits a search into words, capped and de-duplicated', function () {
    expect(SearchTerms::parse('  fortis   dd ')->tokens)->toHaveCount(2)
        ->and(SearchTerms::parse('fortis dd')->tokens[1]->text)->toBe('dd')
        ->and(SearchTerms::parse('a b c d e f g')->tokens)->toHaveCount(SearchTerms::MAX_TOKENS)
        ->and(SearchTerms::parse('dd dd')->tokens)->toHaveCount(1)
        ->and(SearchTerms::parse('   ')->isEmpty())->toBeTrue()
        ->and(SearchTerms::parse(null)->isEmpty())->toBeTrue();
});

it('reads an amount with cents as exactly those cents', function (string $word, int $cents) {
    $token = SearchToken::parse($word);

    expect($token->amountRange)->toBe([$cents, $cents])
        ->and($token->exactAmount)->toBeTrue();
})->with([
    'plain' => ['4405.44', 440544],
    'dollar sign and comma' => ['$4,405.44', 440544],
    'negative' => ['-4405.44', 440544],
    'one decimal' => ['87.3', 8730],
    'cents only' => ['.44', 44],
]);

it('reads a whole number as the whole dollar', function (string $word, array $range) {
    $token = SearchToken::parse($word);

    expect($token->amountRange)->toBe($range)
        ->and($token->exactAmount)->toBeFalse();
})->with([
    'plain' => ['4405', [440500, 440599]],
    'dollar sign and comma' => ['$4,405', [440500, 440599]],
    'trailing point' => ['4405.', [440500, 440599]],
]);

it('does not read words, numbers and dates as amounts', function (string $word) {
    expect(SearchToken::parse($word)->amountRange)->toBeNull();
})->with(['fortis', 'JE-001324', '2026-10-27', '4405.441', '12345678901234567', ',', '$']);

it('reads ISO dates as a day and year-months as a month', function () {
    expect(SearchToken::parse('2026-10-27')->dateRange)->toBe(['2026-10-27', '2026-10-27'])
        ->and(SearchToken::parse('2026-2-3')->dateRange)->toBe(['2026-02-03', '2026-02-03'])
        ->and(SearchToken::parse('2026-10')->dateRange)->toBe(['2026-10-01', '2026-10-31'])
        ->and(SearchToken::parse('2026/02')->dateRange)->toBe(['2026-02-01', '2026-02-28'])
        ->and(SearchToken::parse('2026-13')->dateRange)->toBeNull()
        ->and(SearchToken::parse('2026-02-30')->dateRange)->toBeNull()
        ->and(SearchToken::parse('fortis')->dateRange)->toBeNull();
});

it('names an exact amount only for a single amount with cents', function () {
    expect(SearchTerms::parse('4405.44')->exactAmountCents())->toBe(440544)
        ->and(SearchTerms::parse('4405')->exactAmountCents())->toBeNull()
        ->and(SearchTerms::parse('fortis 4405.44')->exactAmountCents())->toBeNull();
});

it('escapes LIKE wildcards', function () {
    expect(SearchTerms::escapeLike('50%_off\\'))->toBe('50\\%\\_off\\\\');
});
