<?php

namespace App\Services\Banking\Import\Support;

use App\Enums\StatementRowProblem;
use App\Services\Banking\Import\DTO\ParsedTransaction;
use App\Services\Banking\Import\DTO\UnreadRow;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Turns the plain text of a bank-statement PDF into transactions.
 *
 * Two strategies, chosen automatically:
 *
 *  1. Running-balance delta (preferred): when the statement has an opening-balance
 *     row and a trailing balance column, each transaction's SIGN and amount come from
 *     balance[i] − balance[i-1]. This is bank-agnostic and the only reliable way to
 *     read statements (BMO/RBC/TD business etc.) that print UNSIGNED amounts in
 *     separate Withdrawals / Deposits columns — column geometry is never needed. The
 *     amount printed on the row must agree with the step, or the row is reported.
 *
 *  2. Trailing amount (fallback): a leading date, then a signed amount and optional
 *     running balance on the line, for single-signed-amount layouts.
 *
 * On a credit card the balance is what is owed and charges print as plain numbers,
 * payments with a minus or CR; both are turned to the books' side (owed is negative).
 *
 * Dates without a year ("Mar 09") take the year inferred from the statement period.
 * A dated line with an amount that can't be read comes back in `unread`, never as a
 * guess. For genuinely awkward layouts the optional AI layer is the robust path.
 *
 * @phpstan-type MoneyToken array{cents: int, offset: int, marked: bool}
 * @phpstan-type StatementEvent array{date: ?CarbonImmutable, dateText: string, end: int, line: string, tokens: list<MoneyToken>, unreadMoney: bool}
 * @phpstan-type Structured array{transactions: list<ParsedTransaction>, beginDate: ?CarbonImmutable, endDate: ?CarbonImmutable, endBalanceCents: ?int, skipped: int, unread: list<UnreadRow>, dateOrderUnclear: bool, dateFormat: ?string}
 */
final class PdfTextStructurer
{
    /** Amounts in each number format, with the sign or DR/CR/OD marker printed around them. */
    private const MONEY_PATTERNS = [
        '.' => '/\(?-?\p{Sc}?-?(?<![\d.,])\d[\d,]*\.\d{2}(?![.,]?\d|\s?%)\)?(?:-(?=\s|$))?(?:\s?(?:CR|DR|O\/?D)(?![\p{L}\d])|[CD](?![\p{L}\d]))?/iu',
        ',' => '/\(?-?\p{Sc}?-?(?<![\d.,])(?:\d{1,3}(?:[. \x{A0}\x{202F}]\d{3})+|\d+),\d{2}(?![.,]?\d|\s?%)\)?(?:-(?=\s|$))?(?:\s?(?:CR|DR|O\/?D)(?![\p{L}\d])|[CD](?![\p{L}\d]))?/iu',
    ];

    /** Anything written like an amount, in either number format. */
    private const MONEY_LIKE = '/(?<![\d.,\/])(?:\d{1,3}(?:[.,]\d{3})+|\d+)[.,]\d{2}(?![.,\/\-]?\d|\s?%)/u';

    private const OPENING_PATTERN = '/\b(opening balance|balance (brought|carried) forward|previous balance|balance forward)\b/i';

    private const SUMMARY_PATTERN = '/\b(closing|sub-?total|totals?)\b/i';

    /** A date of digits only, whose order the line doesn't show. */
    private const NUMERIC_DATE = '\d{1,2}([\/.\-])\d{1,2}\1(?:\d{4}|\d{2})(?![\d\/.\-])';

    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    /**
     * @return Structured
     */
    public function structure(string $text, bool $dayFirst = false, bool $creditCard = false): array
    {
        // One kind of minus sign, so "−45.00" isn't read as 45.00.
        $text = (string) preg_replace('/\x{2212}|(?<=[\s(])\x{2013}(?=\p{Sc}?\d)/u', '-', $text);

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $closing = $this->closingDate($lines, $dayFirst);
        $year = $closing->year ?? $this->inferYear($lines);
        $dates = DateFormatGuesser::guess($this->numericDates($lines), $dayFirst);
        $separator = $this->decimalSeparator($lines);

        $events = [];
        foreach ($lines as $line) {
            $date = $this->leadingDate($line, $year, $closing, $dates['format']);
            if ($date === null) {
                continue;
            }
            $tokens = $this->moneyTokens($line, $separator, $creditCard);
            $unreadMoney = $this->hasUnreadMoney(substr($line, $date['end']), $separator);
            if ($tokens === [] && ! $unreadMoney) {
                continue;
            }
            $events[] = [...$date, 'line' => $line, 'tokens' => $tokens, 'unreadMoney' => $unreadMoney];
        }

        // A running-balance column + an opening-balance seed lets us sign every row
        // from the balance delta. Otherwise fall back to reading a signed amount.
        $seed = $this->openingSeed($events);

        $built = $seed !== null
            ? $this->byBalanceDelta($events, $seed)
            : $this->byTrailingAmount($events, $creditCard);

        // The running balance on the last row is the most reliable closing balance;
        // only scan the text for a labelled "closing balance" when we have none.
        $built['endBalanceCents'] ??= $this->closingBalance($lines, $separator, $creditCard);

        $numericDates = $dates['ambiguous'] && $events !== [];

        return [...$built, 'dateOrderUnclear' => $numericDates, 'dateFormat' => $numericDates ? $dates['format'] : null];
    }

    /**
     * @param  list<StatementEvent>  $events
     * @return array{transactions: list<ParsedTransaction>, beginDate: ?CarbonImmutable, endDate: ?CarbonImmutable, endBalanceCents: ?int, skipped: int, unread: list<UnreadRow>}
     */
    private function byBalanceDelta(array $events, int $seed): array
    {
        $previous = $seed;
        $transactions = [];
        $unread = [];
        $skipped = 0;
        $beginDate = null;
        $endDate = null;

        foreach ($events as $event) {
            $tokens = $event['tokens'];

            if ($tokens === []) {
                $unread[] = $this->unreadRow($event, StatementRowProblem::Amount);

                continue;
            }

            $balance = $tokens[count($tokens) - 1]['cents'];

            // The opening-balance row only seeds the running balance; never emit it.
            if (preg_match(self::OPENING_PATTERN, $event['line']) === 1) {
                $previous = $balance;

                continue;
            }

            $amount = $balance - $previous;
            $printed = array_map(static fn (array $token): int => abs($token['cents']), array_slice($tokens, 0, -1));
            $agrees = in_array(abs($amount), $printed, true);

            // Summary rows (e.g. "Closing totals") carry column totals, not a running
            // balance — skip without disturbing the running balance. A payee such as
            // "TOTAL FITNESS" isn't one: its amount agrees with the balance step.
            if (! $agrees && preg_match(self::SUMMARY_PATTERN, $event['line']) === 1) {
                continue;
            }

            $previous = $balance;

            if ($event['date'] === null) {
                $unread[] = $this->unreadRow($event, StatementRowProblem::Date);

                continue;
            }

            // The row prints an amount, but not the one the balance moved by: a
            // line before it is missing, or a marker on the balance isn't one we
            // know. Either way the step isn't this transaction's amount.
            if ($printed !== [] && ! $agrees) {
                $unread[] = $this->unreadRow($event, StatementRowProblem::Balance);

                continue;
            }

            if ($amount === 0) {
                $skipped++;

                continue;
            }

            $transactions[] = new ParsedTransaction(
                date: $event['date'],
                amountCents: $amount,
                description: $this->description($event),
                balanceCents: $balance,
                raw: ['line' => trim($event['line'])],
            );

            [$beginDate, $endDate] = $this->extend($beginDate, $endDate, $event['date']);
        }

        // The closing balance is the running balance after the last real transaction.
        $endBalance = $transactions === [] ? null : $previous;

        return ['transactions' => $transactions, 'beginDate' => $beginDate, 'endDate' => $endDate, 'endBalanceCents' => $endBalance, 'skipped' => $skipped, 'unread' => $unread];
    }

    /**
     * @param  list<StatementEvent>  $events
     * @return array{transactions: list<ParsedTransaction>, beginDate: ?CarbonImmutable, endDate: ?CarbonImmutable, endBalanceCents: ?int, skipped: int, unread: list<UnreadRow>}
     */
    private function byTrailingAmount(array $events, bool $creditCard): array
    {
        $transactions = [];
        $unread = [];
        $skipped = 0;
        $beginDate = null;
        $endDate = null;
        $endBalance = null;
        $flip = $creditCard && $this->printsChargesAsNegative($events);

        foreach ($events as $event) {
            $description = $this->description($event);

            if (preg_match(self::OPENING_PATTERN, $event['line']) === 1 || SummaryRow::matches($description)) {
                $skipped++;

                continue;
            }

            $tokens = $event['tokens'];

            $problem = match (true) {
                $event['date'] === null => StatementRowProblem::Date,
                // One of the line's amounts can't be read, so which of the others
                // is the amount and which the balance is a guess.
                $tokens === [] || $event['unreadMoney'] => StatementRowProblem::Amount,
                preg_match(self::SUMMARY_PATTERN, $event['line']) === 1 => StatementRowProblem::MaybeTotal,
                default => null,
            };

            if ($problem !== null) {
                $unread[] = $this->unreadRow($event, $problem);

                continue;
            }

            // Two+ amounts → last is the running balance, the previous the amount.
            $token = $this->amountToken($tokens);
            $amount = $flip && ! $token['marked'] ? -$token['cents'] : $token['cents'];
            $balance = null;

            if (count($tokens) >= 2) {
                $balance = $tokens[count($tokens) - 1]['cents'];
                $endBalance = $balance;
            }

            $transactions[] = new ParsedTransaction(
                date: $event['date'],
                amountCents: $amount,
                description: $description,
                balanceCents: $balance,
                raw: ['line' => trim($event['line'])],
            );

            [$beginDate, $endDate] = $this->extend($beginDate, $endDate, $event['date']);
        }

        return ['transactions' => $transactions, 'beginDate' => $beginDate, 'endDate' => $endDate, 'endBalanceCents' => $endBalance, 'skipped' => $skipped, 'unread' => $unread];
    }

    /**
     * Whether a card statement prints its charges with a minus, against the usual
     * way round. The payment to the card tells: it goes against the charges.
     * Without one, most rows are charges. (The tokens have been turned to the
     * books' side already, where a payment should be positive.)
     *
     * @param  list<StatementEvent>  $events
     */
    private function printsChargesAsNegative(array $events): bool
    {
        $payments = 0;
        $all = 0;

        foreach ($events as $event) {
            $token = $event['tokens'] !== [] ? $this->amountToken($event['tokens']) : null;

            if ($token === null || $token['marked']) {
                continue;
            }

            $all += $token['cents'] <=> 0;
            $payments += preg_match('/\b(?:payment|paiement)\b/i', $event['line']) === 1 ? $token['cents'] <=> 0 : 0;
        }

        return $payments !== 0 ? $payments < 0 : $all > 0;
    }

    /**
     * @param  non-empty-list<MoneyToken>  $tokens
     * @return MoneyToken
     */
    private function amountToken(array $tokens): array
    {
        return $tokens[max(0, count($tokens) - 2)];
    }

    /**
     * The balance on the first opening-balance row, used to seed delta signing.
     *
     * @param  list<StatementEvent>  $events
     */
    private function openingSeed(array $events): ?int
    {
        foreach ($events as $event) {
            if ($event['tokens'] !== [] && preg_match(self::OPENING_PATTERN, $event['line']) === 1) {
                return $event['tokens'][count($event['tokens']) - 1]['cents'];
            }
        }

        return null;
    }

    /**
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function extend(?CarbonImmutable $beginDate, ?CarbonImmutable $endDate, CarbonImmutable $date): array
    {
        if ($beginDate === null || $date->lessThan($beginDate)) {
            $beginDate = $date;
        }
        if ($endDate === null || $date->greaterThanOrEqualTo($endDate)) {
            $endDate = $date;
        }

        return [$beginDate, $endDate];
    }

    /**
     * The date a line starts with; its `date` is null when that day doesn't exist.
     *
     * @return array{date: ?CarbonImmutable, dateText: string, end: int}|null
     */
    private function leadingDate(string $line, int $year, ?CarbonImmutable $closing, string $numericFormat): ?array
    {
        // Full dates that carry their own year.
        $full = '/^\s*(\d{4}-\d{1,2}-\d{1,2}(?!\d)|[A-Za-z]{3,9}\.?\s\d{1,2},?\s(?:19|20)\d{2}(?![\d.,])|\d{1,2}[ -][A-Za-z]{3,9}\.?[ -](?:19|20)\d{2}(?![\d.,]))/u';
        if (preg_match($full, $line, $m, PREG_OFFSET_CAPTURE) === 1) {
            return ['date' => StatementDateParser::parse($m[1][0], 'Y-m-d'), 'dateText' => $m[1][0], 'end' => $m[1][1] + strlen($m[1][0])];
        }

        // "05/03/2026": read in the order the whole statement uses.
        if (preg_match('/^\s*('.str_replace('\1', '\2', self::NUMERIC_DATE).')/', $line, $m, PREG_OFFSET_CAPTURE) === 1) {
            return ['date' => StatementDateParser::parse($m[1][0], $numericFormat), 'dateText' => $m[1][0], 'end' => $m[1][1] + strlen($m[1][0])];
        }

        // "Mar 09" / "Mar. 9" or "09 Mar" — no year.
        $monthFirst = preg_match('/^\s*(([A-Za-z]{3})[a-z]*\.?\s+(\d{1,2}))(?!\d|[.,]\d)/', $line, $m, PREG_OFFSET_CAPTURE) === 1;
        if ($monthFirst || preg_match('/^\s*((\d{1,2})\s+([A-Za-z]{3})[a-z]*\.?)/', $line, $m, PREG_OFFSET_CAPTURE) === 1) {
            $month = self::MONTHS[strtolower($monthFirst ? $m[2][0] : $m[3][0])] ?? null;
            if ($month !== null) {
                return [
                    'date' => $this->makeDate($year, $month, (int) ($monthFirst ? $m[3][0] : $m[2][0]), $closing),
                    'dateText' => $m[1][0],
                    'end' => $m[1][1] + strlen($m[1][0]),
                ];
            }
        }

        // "09-Mar-26".
        if (preg_match('/^\s*(\d{1,2}-[A-Za-z]{3,9}\.?-\d{2})(?!\d)/', $line, $m, PREG_OFFSET_CAPTURE) === 1) {
            return ['date' => StatementDateParser::parse($m[1][0], 'd-M-y'), 'dateText' => $m[1][0], 'end' => $m[1][1] + strlen($m[1][0])];
        }

        return null;
    }

    /**
     * The all-digit dates the dated lines start with.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function numericDates(array $lines): array
    {
        $dates = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*('.str_replace('\1', '\2', self::NUMERIC_DATE).')/', $line, $m) === 1) {
                $dates[] = $m[1];
            }
        }

        return $dates;
    }

    /**
     * How the statement writes its amounts, from all of them together.
     *
     * @param  list<string>  $lines
     */
    private function decimalSeparator(array $lines): string
    {
        $amounts = [];

        foreach ($lines as $line) {
            if (preg_match_all(self::MONEY_LIKE, $line, $matches) > 0) {
                $amounts = [...$amounts, ...$matches[0]];
            }
        }

        return NumberFormatGuesser::guess($amounts)['decimalSeparator'];
    }

    /**
     * Whether part of the line is written like an amount but isn't one in the
     * statement's number format.
     */
    private function hasUnreadMoney(string $text, string $separator): bool
    {
        $unread = false;

        $rest = (string) preg_replace_callback(self::MONEY_PATTERNS[$separator], static function (array $m) use ($separator, &$unread): string {
            $unread = $unread || AmountParser::toCents($m[0], $separator) === null;

            return ' ';
        }, $text);

        return $unread || preg_match(self::MONEY_LIKE, $rest) === 1;
    }

    /**
     * The line's amounts, signed the books' way. On a credit card a plain number
     * is what is owed or charged, so it counts against the account.
     *
     * @return list<MoneyToken>
     */
    private function moneyTokens(string $line, string $separator, bool $creditCard): array
    {
        if (preg_match_all(self::MONEY_PATTERNS[$separator], $line, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $tokens = [];
        foreach ($matches[0] as [$raw, $offset]) {
            $cents = AmountParser::toCents($raw, $separator);
            if ($cents !== null) {
                $marked = AmountParser::isMarked($raw);
                $tokens[] = ['cents' => $creditCard && ! $marked ? -$cents : $cents, 'offset' => $offset, 'marked' => $marked];
            }
        }

        return $tokens;
    }

    /**
     * The text between the date and the first amount.
     *
     * @param  StatementEvent  $event
     */
    private function description(array $event): string
    {
        $length = max(0, ($event['tokens'][0]['offset'] ?? 0) - $event['end']);
        $slice = $length > 0 ? substr($event['line'], $event['end'], $length) : substr($event['line'], $event['end']);

        return trim(preg_replace('/\s+/', ' ', $slice) ?? '');
    }

    /**
     * @param  StatementEvent  $event
     */
    private function unreadRow(array $event, StatementRowProblem $problem): UnreadRow
    {
        // The rest of the line as printed: which part is the amount is the question.
        return new UnreadRow(
            problem: $problem,
            date: $event['dateText'],
            description: trim(preg_replace('/\s+/', ' ', substr($event['line'], $event['end'])) ?? ''),
        );
    }

    /**
     * @param  list<string>  $lines
     */
    private function closingBalance(array $lines, string $separator, bool $creditCard): ?int
    {
        foreach ($lines as $line) {
            if (preg_match('/\b(closing|ending|new)\s+(balance|totals?)\b/i', $line) === 1) {
                $tokens = $this->moneyTokens($line, $separator, $creditCard);
                if ($tokens !== []) {
                    return $tokens[count($tokens) - 1]['cents'];
                }
            }
        }

        return null;
    }

    /**
     * The last day of the statement, when a line names its period with full dates.
     *
     * @param  list<string>  $lines
     */
    private function closingDate(array $lines, bool $dayFirst): ?CarbonImmutable
    {
        $pattern = '/\d{4}-\d{1,2}-\d{1,2}(?!\d)|\p{L}{3,9}\.?\s\d{1,2},?\s(?:19|20)\d{2}(?!\d)|\d{1,2}[ -]\p{L}{3,9}\.?[ -](?:19|20)\d{2}(?!\d)|'.self::NUMERIC_DATE.'/u';

        foreach ($lines as $line) {
            if (preg_match('/\b(period|statement|closing|ending)\b/i', $line) !== 1
                || preg_match_all($pattern, $line, $matches) === 0) {
                continue;
            }

            $format = DateFormatGuesser::guess($matches[0], $dayFirst)['format'];
            $dates = array_filter(array_map(
                static fn (string $value): ?CarbonImmutable => StatementDateParser::parse($value, $format),
                $matches[0],
            ));

            if ($dates !== []) {
                return max($dates);
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     */
    private function inferYear(array $lines): int
    {
        foreach ($lines as $line) {
            if (preg_match('/(20\d{2})/', $line, $m) === 1
                && preg_match('/\b(period|statement|closing|ending|as of|date)\b/i', $line) === 1) {
                return (int) $m[1];
            }
        }

        $counts = [];
        foreach ($lines as $line) {
            if (preg_match_all('/\b(20\d{2})\b/', $line, $mm) > 0) {
                foreach ($mm[1] as $found) {
                    $counts[$found] = ($counts[$found] ?? 0) + 1;
                }
            }
        }

        if ($counts !== []) {
            arsort($counts);

            return (int) array_key_first($counts);
        }

        return CarbonImmutable::now()->year;
    }

    /**
     * A date without a printed year. On a statement that closes in January, its
     * December rows belong to the year before.
     */
    private function makeDate(int $year, int $month, int $day, ?CarbonImmutable $closing): ?CarbonImmutable
    {
        if ($closing !== null && $month > $closing->month + 1) {
            $year--;
        }

        try {
            $date = CarbonImmutable::create($year, $month, $day);
        } catch (Throwable) {
            return null;
        }

        return $date instanceof CarbonImmutable && (int) $date->month === $month && (int) $date->day === $day
            ? $date
            : null;
    }
}
