<?php

namespace App\Services\Banking\Import\Support;

use App\Enums\StatementRowProblem;
use App\Services\Banking\Import\DTO\ParsedTransaction;
use App\Services\Banking\Import\DTO\UnreadRow;
use Carbon\CarbonImmutable;

/**
 * Turns the plain text of a bank-statement PDF into transactions.
 *
 * Two strategies, chosen automatically:
 *
 *  1. Running balance (preferred, {@see PdfRunningBalance}): when the statement prints
 *     balances, each row's SIGN comes from how the balance moves. This is bank-agnostic
 *     and the only reliable way to read statements that print UNSIGNED amounts in
 *     separate Withdrawals / Deposits columns. A row the balances don't prove is
 *     reported.
 *
 *  2. Trailing amount (fallback): a leading date, then a signed amount and optional
 *     balance on the line, for statements without a running balance. Without any sign
 *     either, a bank statement's rows are reported: which are deposits is a guess.
 *
 * On a credit card the balance is what is owed and charges print as plain numbers,
 * payments with a minus or CR; both are turned to the books' side (owed is negative).
 *
 * Dates without a year ("Mar 09") take the year inferred from the statement period,
 * or the latest one possible when none is printed (`yearAssumed`).
 * A row under another one's date takes that date. A row with an amount that can't be
 * read comes back in `unread`, never as a guess. For genuinely awkward layouts the
 * optional AI layer is the robust path.
 *
 * @phpstan-type MoneyToken array{cents: int, offset: int, right: int, marked: bool, signed: bool}
 * @phpstan-type StatementEvent array{date: ?CarbonImmutable, dateText: string, undated: bool, text: string, rest: string, line: string, tokens: list<MoneyToken>, unreadMoney: bool, isBalance: bool, isTotal: bool, inColumn: bool, isEarly: bool, startsDate: bool}
 * @phpstan-type Structured array{transactions: list<ParsedTransaction>, beginDate: ?CarbonImmutable, endDate: ?CarbonImmutable, endBalanceCents: ?int, skipped: int, unread: list<UnreadRow>, dateOrderUnclear: bool, dateFormat: ?string, yearAssumed: bool}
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
        $year = $closing->year ?? $this->printedYear($lines);
        $dates = DateFormatGuesser::guess($this->numericDates($lines), $dayFirst);
        $separator = $this->decimalSeparator($lines);

        $events = $this->events($lines, $year, $closing, $dates['format'], $separator, $creditCard);
        $balances = PdfRunningBalance::of($events);

        $built = $this->followsBalances($balances, $events, $creditCard)
            ? $this->byRunningBalance($events, $balances, $creditCard)
            : $this->byTrailingAmount($events, $creditCard);

        // The running balance on the last row is the most reliable closing balance;
        // only scan the text for a labelled "closing balance" when we have none.
        $built['endBalanceCents'] ??= $this->closingBalance($lines, $separator, $creditCard);

        $numericDates = $dates['ambiguous'] && $events !== [];

        return [
            ...$built,
            'dateOrderUnclear' => $numericDates,
            'dateFormat' => $numericDates ? $dates['format'] : null,
            'yearAssumed' => $year === null && array_any($events, static fn (array $event): bool => StatementDateParser::dayWithoutYear($event['dateText']) !== null),
        ];
    }

    /**
     * The lines with an amount, each with its date. A line without one may be a row
     * under the date above it, once the rows have begun; before that only its
     * opening balance counts, and after the closing balance nothing does.
     *
     * @param  list<string>  $lines
     * @return list<StatementEvent>
     */
    private function events(array $lines, ?int $year, ?CarbonImmutable $closing, string $dateFormat, string $separator, bool $creditCard): array
    {
        $events = [];
        $above = null;
        $inRows = false;

        foreach ($lines as $line) {
            $date = $this->leadingDate($line, $year, $closing, $dateFormat);
            $start = $date['end'] ?? 0;
            $tokens = $this->moneyTokens($line, $separator, $creditCard);
            $unreadMoney = $this->hasUnreadMoney(substr($line, $start), $separator);

            if ($tokens === [] && ! $unreadMoney) {
                // "05 Jan  Contactless purchase", with the amount on the next line.
                if ($date !== null) {
                    $above = [...$date, 'text' => $this->squish(substr($line, $start))];
                }

                continue;
            }

            $text = $this->squish(substr($line, $start, $tokens === [] ? null : max(0, $tokens[0]['offset'] - $start)));
            $isOpening = SummaryRow::isOpeningBalance($text);
            $isClosing = SummaryRow::isClosingBalance($text);
            $continues = $date === null && ($above['text'] ?? '') !== '';

            // Above the table, a summary: only an opening balance matters there. A row
            // after that one but before any date is kept if it stands in the table.
            $isEarly = $date === null && ! $isOpening && ! $inRows && ! $continues;

            if ($isEarly && ($isClosing || $events === [])) {
                continue;
            }

            $rest = $this->squish(substr($line, $start));

            $events[] = [
                'date' => $date !== null ? $date['date'] : ($above['date'] ?? null),
                'dateText' => $date['dateText'] ?? '',
                'undated' => $date === null,
                'text' => $continues ? trim($above['text'].' '.$text) : $text,
                'rest' => $continues ? trim($above['text'].' '.$rest) : $rest,
                'line' => $line,
                'tokens' => $tokens,
                'unreadMoney' => $unreadMoney,
                'isBalance' => $isOpening || $isClosing,
                'isTotal' => SummaryRow::matches($text),
                'inColumn' => $date !== null,
                'isEarly' => $isEarly,
                'startsDate' => $date !== null || $continues,
            ];

            $inRows = ! $isClosing && ($inRows || ($isOpening ? $date !== null : ! $isEarly));
            $above = $date === null && $above === null ? null : [...($date ?? $above), 'text' => ''];
        }

        return $this->markColumns($events);
    }

    /**
     * Mark the rows without a date whose last number ends where the dated rows'
     * numbers do: they stand in the table, where a note or the small print doesn't.
     *
     * @param  list<StatementEvent>  $events
     * @return list<StatementEvent>
     */
    private function markColumns(array $events): array
    {
        $edges = [];

        foreach ($events as $event) {
            if (! $event['undated'] && ! $event['isBalance']) {
                $edges = [...$edges, ...array_column($event['tokens'], 'right')];
            }
        }

        $edges = array_unique($edges);

        $events = array_map(static function (array $event) use ($edges): array {
            $right = $event['tokens'][count($event['tokens']) - 1]['right'] ?? null;
            $event['inColumn'] = ! $event['undated']
                || ($right !== null && array_any($edges, static fn (int $edge): bool => abs($edge - $right) <= 2));

            return $event;
        }, $events);

        return array_values(array_filter($events, static fn (array $event): bool => ! $event['isEarly'] || $event['inColumn']));
    }

    /**
     * Whether the printed balances decide how the rows are read: when they prove
     * most of them, or when nothing else says which amounts are money in. A bank
     * statement with a balance but no sign anywhere then reports its rows; a card's
     * plain amounts are charges.
     *
     * @param  list<StatementEvent>  $events
     */
    private function followsBalances(PdfRunningBalance $balances, array $events, bool $creditCard): bool
    {
        if ($balances->runs && count($balances->amounts) >= count($balances->contradicted)) {
            return true;
        }

        if ($balances->amounts !== [] && [...$balances->contradicted, ...$balances->unchecked, ...$balances->leading] === []) {
            return true;
        }

        return ! $creditCard && ! $this->hasSigns($events)
            && array_any($events, static fn (array $event): bool => $event['isBalance'] || count($event['tokens']) > 1);
    }

    /**
     * @param  list<StatementEvent>  $events
     * @return array{transactions: list<ParsedTransaction>, beginDate: ?CarbonImmutable, endDate: ?CarbonImmutable, endBalanceCents: ?int, skipped: int, unread: list<UnreadRow>}
     */
    private function byRunningBalance(array $events, PdfRunningBalance $balances, bool $creditCard): array
    {
        $amounts = $balances->amounts;
        $printed = $balances->balances;

        // The rows before the first balance have nothing to prove them, but when the
        // rest shows that the statement prints its signs, theirs count too.
        if ($this->printsSigns($events, $amounts, $creditCard)) {
            foreach ($balances->leading as $i) {
                if ($events[$i]['tokens'] !== [] && ! $events[$i]['undated'] && ! $events[$i]['unreadMoney']) {
                    $tokens = $events[$i]['tokens'];
                    $amounts[$i] = $this->amountToken($tokens)['cents'];
                    $printed[$i] = count($tokens) > 1 ? $tokens[count($tokens) - 1]['cents'] : null;
                }
            }
        }

        $transactions = [];
        $unread = [];
        $skipped = 0;
        $beginDate = null;
        $endDate = null;
        $dateHolds = false;

        foreach ($events as $i => $event) {
            $amount = $amounts[$i] ?? null;
            $contradicted = in_array($i, $balances->contradicted, true);

            // A row the figures contradict may follow one that isn't in the text, and
            // that one may have had the next date.
            $dateHolds = match (true) {
                $event['isBalance'] => $dateHolds && $event['undated'],
                $event['startsDate'] => true,
                default => $dateHolds && ! $contradicted,
            };

            $problem = match (true) {
                $amount === null => $this->problemOf($event, $contradicted, in_array($i, [...$balances->unchecked, ...$balances->leading], true)),
                ! $dateHolds => StatementRowProblem::MissingDate,
                $event['date'] === null => StatementRowProblem::Date,
                default => null,
            };

            if ($problem !== null) {
                $unread[] = $this->unreadRow($event, $problem);
            }

            if ($problem !== null || $amount === null) {
                continue;
            }

            if ($amount === 0) {
                $skipped++;

                continue;
            }

            $transactions[] = new ParsedTransaction(
                date: $event['date'],
                amountCents: $amount,
                description: $event['text'],
                balanceCents: $printed[$i] ?? null,
                raw: ['line' => trim($event['line'])],
            );

            [$beginDate, $endDate] = $this->extend($beginDate, $endDate, $event['date']);
        }

        return [
            'transactions' => $transactions,
            'beginDate' => $beginDate,
            'endDate' => $endDate,
            'endBalanceCents' => $transactions === [] ? null : $balances->closing,
            'skipped' => $skipped,
            'unread' => $unread,
        ];
    }

    /**
     * Why the balances don't prove a row; null for one that is no transaction.
     *
     * @param  StatementEvent  $event
     */
    private function problemOf(array $event, bool $contradicted, bool $unchecked): ?StatementRowProblem
    {
        return match (true) {
            ! $contradicted && ! $unchecked => null,
            $event['tokens'] === [] || $event['unreadMoney'] => StatementRowProblem::Amount,
            $event['undated'] => StatementRowProblem::MissingDate,
            $event['date'] === null => StatementRowProblem::Date,
            $contradicted => StatementRowProblem::Balance,
            default => StatementRowProblem::Direction,
        };
    }

    /**
     * Whether the signs the statement prints are the ones its balances prove.
     *
     * @param  list<StatementEvent>  $events
     * @param  array<int, int>  $amounts
     */
    private function printsSigns(array $events, array $amounts, bool $creditCard): bool
    {
        return ($creditCard || $this->hasSigns($events)) && array_all(
            $amounts,
            static fn (int $amount, int $i): bool => in_array($amount, array_column($events[$i]['tokens'], 'cents'), true),
        );
    }

    /**
     * Whether any dated row prints an amount with a minus, parentheses, DR or CR.
     * The last of several numbers may be an overdrawn balance, which says nothing
     * about the amounts.
     *
     * @param  list<StatementEvent>  $events
     */
    private function hasSigns(array $events): bool
    {
        return array_any($events, fn (array $event): bool => ! $event['undated'] && ! $event['isBalance'] && $event['tokens'] !== []
            && $this->amountToken($event['tokens'])['signed']);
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
            if ($event['isBalance'] || $event['isTotal'] || ! $event['inColumn']) {
                $skipped++;

                continue;
            }

            $tokens = $event['tokens'];

            $problem = match (true) {
                $event['undated'] => StatementRowProblem::MissingDate,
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
                description: $event['text'],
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

            if ($token === null || $token['marked'] || $event['undated'] || $event['isBalance']) {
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
    private function leadingDate(string $line, ?int $year, ?CarbonImmutable $closing, string $numericFormat): ?array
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
                $tokens[] = [
                    'cents' => $creditCard && ! $marked ? -$cents : $cents,
                    'offset' => $offset,
                    'right' => mb_strlen(substr($line, 0, $offset + strlen($raw))),
                    'marked' => $marked,
                    'signed' => $marked || strpbrk($raw, '-(') !== false,
                ];
            }
        }

        return $tokens;
    }

    private function squish(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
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
            description: $event['rest'],
        );
    }

    /**
     * @param  list<string>  $lines
     */
    private function closingBalance(array $lines, string $separator, bool $creditCard): ?int
    {
        foreach ($lines as $line) {
            if (SummaryRow::mentionsClosingBalance((string) preg_replace(self::MONEY_PATTERNS[$separator], ':', $line))) {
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
    private function printedYear(array $lines): ?int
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

        return null;
    }

    /**
     * A date without a printed year: in the statement's, or when it has none, the last
     * time that day came round.
     */
    private function makeDate(?int $year, int $month, int $day, ?CarbonImmutable $closing): ?CarbonImmutable
    {
        return match (true) {
            $closing !== null => StatementDateParser::inStatement($month, $day, $closing),
            $year !== null => StatementDateParser::inFormat("{$year}-{$month}-{$day}", 'Y-m-d'),
            default => StatementDateParser::lastBefore($month, $day, CarbonImmutable::today()),
        };
    }
}
