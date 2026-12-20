<?php

namespace App\Services\Banking\Import\Mapping;

use App\Services\Banking\Import\DTO\ColumnMapping;
use App\Services\Banking\Import\Support\AmountParser;
use App\Services\Banking\Import\Support\DateFormatGuesser;
use App\Services\Banking\Import\Support\MoneyDirection;
use App\Services\Banking\Import\Support\NumberFormatGuesser;
use App\Services\Banking\Import\Support\RowAmounts;
use App\Services\Banking\Import\Support\RunningBalance;
use App\Services\Banking\Import\Support\StatementDateParser;
use Illuminate\Support\Str;

/**
 * Deterministically guesses how a bank's CSV / Excel columns map to a transaction
 * by matching header labels against synonym sets, then reading the data to pin
 * down the date format, decimal separator, and (where a running-balance column
 * exists) the sign convention. Returns null when it cannot find at least a date
 * and an amount — the caller then falls back to the manual wizard or the AI layer.
 */
final class ColumnMappingDetector
{
    /** @var list<string> */
    private const DATE = ['date', 'transaction date', 'posted date', 'posting date', 'date posted', 'trans date', 'value date', 'effective date', 'transaction date posted'];

    /** @var list<string> */
    private const DESCRIPTION = ['description', 'memo', 'payee', 'details', 'narrative', 'transaction', 'name', 'particulars', 'merchant', 'note', 'libelle'];

    /** @var list<string> */
    private const AMOUNT = ['amount', 'transaction amount', 'value', 'amount (cad)', 'amount (usd)', 'net amount', 'montant'];

    /** Money OUT of the account (a credit to an asset bank in the ledger). */
    private const DEBIT = ['debit', 'withdrawal', 'withdrawals', 'money out', 'paid out', 'payment', 'payments', 'debit amount', 'withdrawal amount', 'funds out', 'outflow', 'retrait', 'retraits'];

    /** Money INTO the account (a debit to an asset bank in the ledger). */
    private const CREDIT = ['credit', 'deposit', 'deposits', 'money in', 'paid in', 'credit amount', 'deposit amount', 'funds in', 'inflow', 'depot', 'depots'];

    /** @var list<string> */
    private const BALANCE = ['balance', 'running balance', 'balance amount', 'ledger balance', 'account balance', 'solde'];

    /** @var list<string> */
    private const CHECK = ['cheque', 'check', 'cheque number', 'check number', 'cheque no', 'check no', 'chq', 'serial'];

    /**
     * @param  list<string>  $headers
     * @param  list<array<string, ?string>>  $rows  every row: the one date that tells day first from month first may be the last
     * @param  bool  $dayFirst  how to read dates that could be either
     */
    public function detect(array $headers, array $rows, bool $dayFirst = false): ?ColumnMapping
    {
        $date = $this->match($headers, self::DATE);

        if ($date === null) {
            return null;
        }

        // "Debit/Credit" may head the amounts or the words that go with them, so a
        // column without any amount in it isn't one of these.
        $other = [$date, ...array_filter($headers, fn (string $header): bool => ! $this->mayHoldAmounts($rows, $header))];

        $debit = $this->match($headers, self::DEBIT, exclude: $other);
        // One "Debit/Credit" column is a signed amount, not both sides at once.
        $credit = $this->match($headers, self::CREDIT, exclude: array_filter([...$other, $debit]));
        $amount = $this->match($headers, self::AMOUNT, exclude: array_filter([...$other, $debit, $credit]));

        $balance = $this->match($headers, self::BALANCE, exclude: $other);
        $check = $this->match($headers, self::CHECK);

        $used = array_filter([$date, $debit, $credit, $amount, $balance, $check]);
        $descriptions = $this->descriptionColumns($headers, $used);

        $dateGuess = DateFormatGuesser::guess($this->values($rows, [$date]), $dayFirst);

        if ($debit !== null && $credit !== null) {
            return new ColumnMapping(
                amountMode: 'debit_credit',
                dateColumn: $date,
                descriptionColumns: $descriptions,
                debitColumn: $debit,
                creditColumn: $credit,
                balanceColumn: $balance,
                checkNumberColumn: $check,
                dateFormat: $dateGuess['format'],
                decimalSeparator: NumberFormatGuesser::guess($this->values($rows, [$debit, $credit, $balance]))['decimalSeparator'],
            );
        }

        if ($amount === null) {
            // A lone credit or debit column still works as a signed single column.
            $amount = $credit ?? $debit;
        }

        if ($amount === null) {
            return null;
        }

        $decimal = NumberFormatGuesser::guess($this->values($rows, [$amount, $balance]))['decimalSeparator'];

        $mapping = new ColumnMapping(
            amountMode: 'single',
            dateColumn: $date,
            descriptionColumns: $descriptions,
            amountColumn: $amount,
            balanceColumn: $balance,
            checkNumberColumn: $check,
            dateFormat: $dateGuess['format'],
            decimalSeparator: $decimal,
        );

        $direction = $this->directionColumn($headers, $rows, $mapping);

        if ($direction === null) {
            return $mapping->withFormats($dateGuess['format'], $decimal, $this->detectFlipSign($rows, $mapping));
        }

        return ColumnMapping::fromArray([
            ...$mapping->withDirection($direction)->toArray(),
            'descriptionColumns' => $this->descriptionColumns($headers, [...$used, $direction]),
        ]);
    }

    /**
     * The column that says whether each amount is a debit or a credit, when the
     * amounts don't show it: "Debit/Credit", "DR/CR", "Transaction Type". Null when
     * there is none, or when the amounts carry the right sign already.
     *
     * @param  list<string>  $headers
     * @param  list<array<string, ?string>>  $rows
     */
    public function directionColumn(array $headers, array $rows, ColumnMapping $mapping): ?string
    {
        if ($mapping->amountMode === 'debit_credit' || $mapping->amountColumn === null || $mapping->directionColumn !== null) {
            return null;
        }

        return array_find(
            array_values(array_diff($headers, array_filter([$mapping->dateColumn, $mapping->amountColumn, $mapping->balanceColumn]))),
            fn (string $header): bool => $this->saysDirection($rows, $mapping, $header),
        );
    }

    /**
     * Whether the column's words are needed to sign the amounts.
     *
     * @param  list<array<string, ?string>>  $rows
     */
    private function saysDirection(array $rows, ColumnMapping $mapping, string $header): bool
    {
        $signs = new RowAmounts($mapping->withDirection($header), $rows)->signs;
        $in = array_sum($signs[MoneyDirection::IN]);
        $out = array_sum($signs[MoneyDirection::OUT]);
        $bothWays = $in > 0 && $out > 0;
        $words = $this->values($rows, [$header]);

        // Most rows must say it. One word alone, or a lone letter, only counts under
        // a heading that means it: "Credit" may be the kind of card.
        if ($in + $out === 0 || ($in + $out) * 2 < count($this->values($rows, [$mapping->amountColumn]))
            || (! MoneyDirection::isHeading($header) && (! $bothWays || array_all($words, MoneyDirection::isLetter(...))))) {
            return false;
        }

        if ($signs[MoneyDirection::IN][-1] + $signs[MoneyDirection::OUT][-1] === 0) {
            return $out > 0;
        }

        // Some amounts have a minus. Where it goes with the debits, the amounts say
        // enough by themselves.
        if (! $bothWays || $signs[MoneyDirection::OUT][1] + $signs[MoneyDirection::IN][-1] === 0) {
            return false;
        }

        // "Debit" may also be the card a refund went back to: the running balance
        // knows whether to follow the sign or the word.
        return $this->balanceSteps($rows, $mapping)['with'] <= $this->balanceSteps($rows, $mapping->withDirection($header))['with'];
    }

    /**
     * Whether the file contradicts itself about which amounts are money in: the
     * running balance goes up for some and down for others, or the same word
     * (debit) stands beside amounts with and without a minus and no balance tells
     * which is the reversal.
     *
     * @param  list<array<string, ?string>>  $rows
     */
    public function signIsUnclear(array $rows, ColumnMapping $mapping): bool
    {
        if ($mapping->amountMode === 'debit_credit') {
            return false;
        }

        $steps = $this->balanceSteps($rows, $mapping);

        if ($steps['with'] + $steps['against'] > 0) {
            return $steps['with'] > 0 && $steps['against'] > 0;
        }

        return array_any(
            new RowAmounts($mapping, $rows)->signs,
            static fn (array $signs): bool => $signs[1] > 0 && $signs[-1] > 0,
        );
    }

    /**
     * Whether a column can hold the amounts: one that is filled in, but never with
     * an amount, can't.
     *
     * @param  list<array<string, ?string>>  $rows
     */
    private function mayHoldAmounts(array $rows, string $header): bool
    {
        $values = $this->values($rows, [$header]);

        return $values === [] || array_any($values, static fn (string $value): bool => AmountParser::isBlank($value)
            || AmountParser::toCents($value) !== null
            || AmountParser::toCents($value, ',') !== null);
    }

    /**
     * A rough 0–1 confidence: 1.0 when the core roles matched by exact header name.
     *
     * @param  list<string>  $headers
     */
    public function confidence(array $headers, ColumnMapping $mapping): float
    {
        $score = 0.0;
        $score += $this->isExact($mapping->dateColumn, self::DATE) ? 0.4 : 0.2;

        if ($mapping->amountMode === 'debit_credit') {
            $score += $this->isExact($mapping->debitColumn, self::DEBIT) ? 0.3 : 0.15;
            $score += $this->isExact($mapping->creditColumn, self::CREDIT) ? 0.3 : 0.15;
        } else {
            $score += $this->isExact($mapping->amountColumn, array_merge(self::AMOUNT, self::CREDIT, self::DEBIT)) ? 0.5 : 0.25;
        }

        return min(1.0, round($score, 2));
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $synonyms
     * @param  list<string>  $exclude
     */
    private function match(array $headers, array $synonyms, array $exclude = []): ?string
    {
        // Exact, normalized match wins over a substring match.
        foreach ($headers as $header) {
            if (in_array($header, $exclude, true)) {
                continue;
            }
            if (in_array($this->norm($header), $synonyms, true)) {
                return $header;
            }
        }

        foreach ($headers as $header) {
            if (in_array($header, $exclude, true)) {
                continue;
            }
            $norm = $this->norm($header);
            foreach ($synonyms as $synonym) {
                if ($norm !== '' && str_contains($norm, $synonym)) {
                    return $header;
                }
            }
        }

        return null;
    }

    /**
     * Unmatched text-ish columns become the description, in header order.
     *
     * @param  list<string>  $headers
     * @param  array<int, string>  $used
     * @return list<string>
     */
    private function descriptionColumns(array $headers, array $used): array
    {
        $explicit = $this->match($headers, self::DESCRIPTION, exclude: array_values($used));

        if ($explicit !== null) {
            return [$explicit];
        }

        return [];
    }

    private function isExact(?string $header, array $synonyms): bool
    {
        return $header !== null && in_array($this->norm($header), $synonyms, true);
    }

    /**
     * Every non-blank value of the given columns.
     *
     * @param  list<array<string, ?string>>  $rows
     * @param  array<int, ?string>  $columns
     * @return list<string>
     */
    public function values(array $rows, array $columns): array
    {
        $values = [];

        foreach (array_filter($columns) as $column) {
            foreach ($rows as $row) {
                if (trim((string) ($row[$column] ?? '')) !== '') {
                    $values[] = (string) $row[$column];
                }
            }
        }

        return $values;
    }

    /**
     * When a running-balance column is present, confirm the single amount column's
     * sign by checking that each balance step equals the (assumed money-in-positive)
     * amount. If the steps consistently match the negated amount, the column is
     * positive-for-withdrawals and we flip it. For bank accounts: a card's balance
     * is what is owed (see {@see cardChargesArePositive()}).
     *
     * Steps both ways prove nothing: {@see signIsUnclear()}.
     *
     * @param  list<array<string, ?string>>  $rows
     */
    private function detectFlipSign(array $rows, ColumnMapping $mapping): bool
    {
        $steps = $this->balanceSteps($rows, $mapping);

        return $steps['against'] > 0 && $steps['with'] === 0;
    }

    /**
     * @param  list<array<string, ?string>>  $rows
     * @return array{with: int, against: int}
     */
    private function balanceSteps(array $rows, ColumnMapping $mapping): array
    {
        return RunningBalance::steps(
            $this->amountsAndBalances($rows, $mapping),
            $this->newestFirst($rows, (string) $mapping->dateColumn, $mapping->dateFormat),
        );
    }

    /**
     * Whether a credit card file with one amount column counts charges as
     * positive. The balance says so when there is one: it is what is owed, which
     * a charge raises. Otherwise, a card statement is mostly charges. Only a
     * suggestion: the person confirms it.
     *
     * @param  list<array<string, ?string>>  $rows
     */
    public function cardChargesArePositive(array $rows, ColumnMapping $mapping): bool
    {
        $plain = $mapping->withFormats($mapping->dateFormat, $mapping->decimalSeparator, flipSign: false);
        $pairs = $this->amountsAndBalances($rows, $plain);
        $steps = $this->balanceSteps($rows, $plain);
        $direction = $steps['with'] <=> $steps['against'];

        if ($direction !== RunningBalance::UNKNOWN) {
            $owedIsPositive = array_sum(array_map(static fn (array $pair): int => $pair['balance'] <=> 0, $pairs)) >= 0;

            return ($direction === RunningBalance::WITH_AMOUNTS) === $owedIsPositive;
        }

        $signs = array_map(
            static fn (string $value): int => AmountParser::isMarked($value) ? 0 : (AmountParser::toCents($value, $mapping->decimalSeparator) ?? 0) <=> 0,
            $this->values($rows, [$mapping->amountColumn]),
        );

        return array_sum($signs) >= 0;
    }

    /**
     * The rows with a balance, with their amounts as the mapping reads them. An
     * amount with a DR or CR marker counts as 0: it says nothing about what the
     * plain numbers mean.
     *
     * @param  list<array<string, ?string>>  $rows
     * @return list<array{amount: int, balance: int}>
     */
    private function amountsAndBalances(array $rows, ColumnMapping $mapping): array
    {
        $pairs = [];
        $amounts = new RowAmounts($mapping, $rows);

        foreach ($rows as $row) {
            $balance = AmountParser::toCents($row[$mapping->balanceColumn ?? ''] ?? null, $mapping->decimalSeparator);

            if ($balance !== null) {
                $amount = AmountParser::isMarked($row[$mapping->amountColumn ?? ''] ?? null) ? 0 : $amounts->read($row);
                $pairs[] = ['amount' => is_int($amount) ? $amount : 0, 'balance' => $balance];
            }
        }

        return $pairs;
    }

    /**
     * @param  list<array<string, ?string>>  $rows
     */
    private function newestFirst(array $rows, string $dateColumn, string $dateFormat): ?bool
    {
        $dates = array_values(array_filter(array_map(
            static fn (string $value) => StatementDateParser::parse($value, $dateFormat),
            $this->values($rows, [$dateColumn]),
        )));

        $first = $dates[0] ?? null;
        $last = $dates[count($dates) - 1] ?? null;

        return $first === null || $last === null || $first->equalTo($last) ? null : $first->greaterThan($last);
    }

    private function norm(string $header): string
    {
        $lower = strtolower(Str::ascii(trim($header)));
        $collapsed = preg_replace('/[^a-z0-9]+/', ' ', $lower) ?? $lower;

        return trim($collapsed);
    }
}
