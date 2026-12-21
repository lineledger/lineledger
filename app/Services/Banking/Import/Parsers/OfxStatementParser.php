<?php

namespace App\Services\Banking\Import\Parsers;

use App\Enums\BankStatementFormat;
use App\Enums\StatementRowProblem;
use App\Services\Banking\Import\Contracts\StatementParser;
use App\Services\Banking\Import\DTO\ParsedStatement;
use App\Services\Banking\Import\DTO\ParsedTransaction;
use App\Services\Banking\Import\DTO\ParseOptions;
use App\Services\Banking\Import\DTO\StatementProbe;
use App\Services\Banking\Import\DTO\UnreadRow;
use App\Services\Banking\Import\Support\AmountParser;
use App\Services\Banking\Import\Support\NumberFormatGuesser;
use App\Services\Banking\Import\Support\StatementDateParser;
use App\Services\Banking\Import\Support\TextEncoding;
use Carbon\CarbonImmutable;

/**
 * Parses the OFX family (OFX, QFX, QBO) with no external dependency. These formats
 * are structured and standardized, so there is never a column mapping: each
 * <STMTTRN> carries a signed <TRNAMT>, a <DTPOSTED>, a unique <FITID> (perfect
 * dedup), and a description. Field values are pulled with a tolerant regex that
 * works for both SGML (OFX 1.x, unclosed tags) and XML (OFX 2.x, closed tags).
 *
 * OFX TRNAMT is already signed the way we store amount_cents (deposit / card
 * payment positive; withdrawal / card charge negative), so no flipping is needed.
 */
final class OfxStatementParser implements StatementParser
{
    public function supports(BankStatementFormat $format): bool
    {
        return $format->isOfxFamily();
    }

    public function sniff(string $absolutePath, BankStatementFormat $format, ParseOptions $options = new ParseOptions): StatementProbe
    {
        $statement = $this->parse($absolutePath, $format, $options);

        return new StatementProbe(
            format: $format,
            needsMapping: false,
            beginDate: $statement->beginDate,
            endDate: $statement->endDate,
            endBalanceCents: $statement->endBalanceCents,
        );
    }

    public function parse(string $absolutePath, BankStatementFormat $format, ParseOptions $options): ParsedStatement
    {
        $content = TextEncoding::toUtf8((string) file_get_contents($absolutePath));

        // Isolate the transaction list so statement-level fields (e.g. LEDGERBAL)
        // can't bleed into the last transaction when SGML omits closing tags.
        $listRegion = $this->between($content, 'BANKTRANLIST') ?? $content;

        $chunks = preg_split('/<STMTTRN>/i', $listRegion) ?: [];
        array_shift($chunks); // drop the preamble before the first transaction

        $chunks = array_map($this->untilTransactionEnd(...), $chunks);
        $ledger = $this->between($content, 'LEDGERBAL');
        $balance = $ledger !== null ? $this->field($ledger, 'BALAMT') : null;

        // Some banks write decimal commas ("-45,00"). An amount that doesn't show
        // which mark is which ("1,250") follows the rest of the file.
        $decimalSeparator = NumberFormatGuesser::guess([
            ...array_map(fn (string $chunk): string => (string) $this->field($chunk, 'TRNAMT'), $chunks),
            (string) $balance,
        ])['decimalSeparator'];

        $transactions = [];
        $unread = [];
        foreach ($chunks as $i => $chunk) {
            $amountText = $this->field($chunk, 'TRNAMT');
            $dateText = $this->field($chunk, 'DTPOSTED');
            $amount = $this->cents($amountText, $decimalSeparator);
            $date = $this->date($dateText);

            if ($amount === null || $date === null) {
                $unread[] = new UnreadRow(
                    problem: $date === null ? StatementRowProblem::Date : StatementRowProblem::Amount,
                    row: $i + 1,
                    date: (string) $dateText,
                    description: $this->description($chunk),
                    amount: (string) $amountText,
                );

                continue;
            }

            $transactions[] = new ParsedTransaction(
                date: $date,
                amountCents: $amount,
                description: $this->description($chunk),
                externalId: $this->field($chunk, 'FITID'),
                checkNumber: $this->field($chunk, 'CHECKNUM'),
                raw: ['ofx' => trim($chunk)],
            );
        }

        return new ParsedStatement(
            transactions: $transactions,
            beginDate: $this->date($this->field($content, 'DTSTART')),
            endDate: $this->date($this->field($content, 'DTEND'))
                ?? ($ledger !== null ? $this->date($this->field($ledger, 'DTASOF')) : null),
            endBalanceCents: $this->cents($balance, $decimalSeparator),
            currency: $this->field($content, 'CURDEF'),
            meta: ['parser' => 'ofx', 'format' => $format->value, 'ai_used' => false],
            unreadRows: $unread,
        );
    }

    /**
     * NAME plus MEMO, joined — OFX splits payee and detail across the two.
     */
    private function description(string $chunk): string
    {
        $parts = array_filter([
            $this->field($chunk, 'NAME'),
            $this->field($chunk, 'MEMO'),
        ]);

        return implode(' ', $parts);
    }

    /**
     * Read a single OFX field value. The character class stops at the next tag
     * (XML closing tag) or newline (SGML), so it handles both dialects.
     */
    private function field(string $haystack, string $tag): ?string
    {
        if (preg_match('/<'.$tag.'>([^<\r\n]+)/i', $haystack, $m) === 1) {
            $value = trim($m[1]);

            return $value === '' ? null : $value;
        }

        return null;
    }

    /**
     * The inner text of a container tag, tolerant of a missing closing tag.
     */
    private function between(string $content, string $tag): ?string
    {
        if (preg_match('/<'.$tag.'>(.*?)<\/'.$tag.'>/is', $content, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private function untilTransactionEnd(string $chunk): string
    {
        foreach (['</STMTTRN>', '<STMTTRN>', '</BANKTRANLIST>'] as $marker) {
            $pos = stripos($chunk, $marker);
            if ($pos !== false) {
                $chunk = substr($chunk, 0, $pos);
            }
        }

        return $chunk;
    }

    private function cents(?string $value, string $decimalSeparator): ?int
    {
        return AmountParser::toCents($value, AmountParser::decimalSeparatorIn($value) ?? $decimalSeparator);
    }

    private function date(?string $value): ?CarbonImmutable
    {
        return StatementDateParser::inFormat(substr((string) $value, 0, 8), 'Ymd');
    }
}
