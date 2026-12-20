<?php

namespace App\Services\Banking\Import;

use App\Enums\BankStatementImportStatus;
use App\Enums\SensitiveFeature;
use App\Enums\StatementLineMatchStatus;
use App\Models\BankImportProfile;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Services\Banking\Import\Contracts\StatementIntelligence;
use App\Services\Banking\Import\DTO\ColumnMapping;
use App\Services\Banking\Import\DTO\ParsedStatement;
use App\Services\Banking\Import\DTO\ParseOptions;
use App\Services\Banking\Import\DTO\StatementProbe;
use App\Services\Banking\Import\DTO\UnreadRow;
use App\Services\Banking\Import\Mapping\ColumnMappingDetector;
use App\Services\Banking\Import\Support\DateFormatGuesser;
use App\Services\Banking\Import\Support\StatementDateParser;
use App\Services\Banking\Import\Support\StatementFingerprint;
use App\Support\Locales;
use App\Support\Security\SensitiveFeatureGate;
use App\Support\Storage\TemporaryLocalFile;
use RuntimeException;
use Throwable;

/**
 * Drives one import from its uploaded file through parse → persist → match. Callers
 * must have `current_company` bound (the queued job binds it; the wizard runs inside
 * a request). For tabular formats it resolves a column mapping in priority order:
 * an explicit mapping (the wizard) → a saved profile (by header signature) → the
 * deterministic detector → otherwise it pauses at NeedsMapping for the user.
 *
 * A credit card statement with one signed amount column also pauses, with the
 * detected mapping filled in: nothing in such a file says whether its charges
 * are positive (AMEX, most card exports) or negative, and guessing wrong books
 * every charge as a payment. A running balance doesn't settle it for a card:
 * most show the amount owed, which rises with each charge, so the detector's
 * balance check (written for bank accounts) reads it backwards. The same goes for
 * dates that could be day first or month first, for amounts like "1.250", and for
 * amounts whose sign the running balance contradicts, and, each time, for the
 * statement's last day when its dates have no year. A file that says debit or
 * credit beside each amount has answered the sign itself.
 *
 * Rows that can't be read are listed on the import (`parse_meta.unread_rows`).
 */
class StatementImportProcessor
{
    /** How many unreadable rows an import lists by name; the rest are counted. */
    private const UNREAD_ROWS_KEPT = 100;

    public function __construct(
        private readonly StatementParserManager $parsers,
        private readonly StatementMatcher $matcher,
        private readonly StatementIntelligence $intelligence,
        private readonly ColumnMappingDetector $detector,
    ) {}

    public function process(BankStatementImport $import, ?ColumnMapping $mapping = null): void
    {
        $import->forceFill(['status' => BankStatementImportStatus::Parsing->value, 'error_message' => null])->save();

        $attachment = $import->attachment()->first();

        if ($attachment === null || ! $attachment->hasOwnFile()) {
            throw new RuntimeException(Locales::using(
                Locales::forDocument(null, $import->account?->company),
                fn (): string => __('Statement import #:id has no uploaded file.', ['id' => $import->id]),
            ));
        }

        // The parsers take a filesystem path — `pdftotext` is a separate process
        // and the tabular/OFX readers `fopen()` — so on object storage the blob
        // is streamed to scratch space for the duration of the parse.
        TemporaryLocalFile::with(
            $attachment->disk,
            $attachment->path,
            fn (string $path) => $this->parseAndMatch($import, $path, $mapping),
        );
    }

    /**
     * The parse → persist → match body, given a readable local path. Split out
     * so the temporary copy's lifetime brackets every use of `$path`.
     */
    private function parseAndMatch(BankStatementImport $import, string $path, ?ColumnMapping $mapping): void
    {
        $format = $import->source_format;
        $parser = $this->parsers->for($format);
        $useAi = $this->aiAllowed($import);
        $tabular = $format->needsColumnMapping();
        $confirmed = $mapping !== null;
        $probe = null;
        $profile = null;
        // What is wrong with a file is kept on the import, for everyone who opens it.
        $language = Locales::forDocument(null, $import->account?->company);

        try {
            if ($tabular) {
                $probe = Locales::using($language, fn () => $parser->sniff($path, $format, ParseOptions::forAccount($import->account)));
            }

            if ($probe !== null && $mapping === null) {
                $profile = $this->profileFor($import, $probe->headerSignature);
                $mapping = $profile !== null ? ColumnMapping::fromArray($profile->mapping) : $probe->detectedMapping;

                // Last resort before asking the user: let the optional AI layer infer the
                // mapping from a sample. The full file is still parsed deterministically.
                if ($mapping === null && $useAi) {
                    $mapping = $this->intelligence->inferMapping($probe->headers, $probe->sampleRows);
                }

                if ($mapping === null) {
                    $this->askForMapping($import, $probe, null, [
                        // True only when the AI layer was meant to help but the service
                        // was unreachable — lets the wizard say so instead of failing silently.
                        'ai_unavailable' => $useAi && $this->intelligence->lastError() !== null,
                    ]);

                    return;
                }
            }

            $statement = Locales::using($language, fn () => $parser->parse($path, $format, ParseOptions::forAccount($import->account, $mapping, $useAi)));
        } catch (Throwable $e) {
            $import->forceFill([
                'status' => BankStatementImportStatus::Failed->value,
                'error_message' => Locales::storedMessage(Locales::using($language, fn (): string => $this->failureMessage($e)), $language),
            ])->save();

            return;
        }

        if ($probe !== null && $this->needsAnswers($import, $probe, $statement, $mapping, $confirmed, $profile)) {
            return;
        }

        $this->persistLines($import, $statement);

        $import->forceFill([
            'status' => BankStatementImportStatus::Matching->value,
            'mapping' => $mapping?->toArray(),
            'statement_begin_date' => $statement->beginDate?->toDateString(),
            'statement_end_date' => $statement->endDate?->toDateString(),
            'statement_end_balance_cents' => $statement->endBalanceCents,
            'parse_meta' => [
                ...$statement->meta,
                ...$this->unreadRowsMeta($statement),
                // A PDF has no mapping step to settle it in, so the review says how
                // its dates were read.
                'date_order_assumed' => ! $tabular && $statement->dateOrderUnclear ? ($statement->meta['date_format'] ?? null) : null,
                'year_assumed' => $statement->meta['year_assumed'] ?? false,
            ],
        ])->save();

        $this->matcher->match($import); // advances to Ready and writes the counts
    }

    /**
     * Pause at the mapping step when the person has to settle something before
     * anything is imported; false when the mapping can be used as it is.
     *
     * A mapping nobody confirmed (detected, or inferred by AI) is never trusted
     * with what the file itself can't say: a card's sign, day first or month
     * first, and which mark is the decimal one. A saved profile is, unless it
     * leaves rows unread that another format would read, or it dates from before
     * debit and credit columns were read and the file has one. And a file none of
     * whose rows can be read comes back rather than arriving empty.
     */
    private function needsAnswers(BankStatementImport $import, StatementProbe $probe, ParsedStatement $statement, ColumnMapping $mapping, bool $confirmed, ?BankImportProfile $profile): bool
    {
        $options = ParseOptions::forAccount($import->account, $mapping);
        $guessed = ! $confirmed && $profile === null;
        $orderGuessed = $guessed || ($profile !== null && $this->dateOrderWasGuessed($profile, $options));
        $misread = ($statement->transactions === [] && $statement->unreadRows !== [])
            || (! $confirmed && $statement->betterMapping !== null);

        $suggested = $statement->betterMapping ?? $mapping;

        // Which amounts are money in is asked once: someone who saw the question may
        // leave a debit or credit column out on purpose.
        $signAnswered = $profile !== null
            ? data_get($profile->mapping, 'directionColumn', false) !== false
            : (bool) data_get($import->parse_meta, 'confirm_sign', false);
        $saysDirection = $statement->directionColumn !== null && ! $signAnswered;

        if ($saysDirection) {
            $suggested = $suggested->withDirection((string) $statement->directionColumn);
        }

        $asks = [
            'confirm_card_sign' => $guessed && $options->creditCard && $suggested->amountMode !== 'debit_credit' && $suggested->directionColumn === null,
            'confirm_sign' => $saysDirection || ($statement->signUnclear && ! $signAnswered),
            'confirm_date_order' => $statement->dateOrderUnclear && ($orderGuessed || $suggested->dateFormat !== $mapping->dateFormat),
            'confirm_number_format' => $guessed && $statement->numberFormatUnclear,
            'confirm_closing_date' => $statement->closingDateGuess !== null,
        ];

        if (! $misread && ! in_array(true, $asks, true)) {
            return false;
        }

        if ($asks['confirm_card_sign']) {
            $suggested = $suggested->withFormats(
                $suggested->dateFormat,
                $suggested->decimalSeparator,
                $this->detector->cardChargesArePositive($probe->sampleRows, $suggested),
            );
        }

        // Start from the organization's own order, whoever guessed the other one.
        if ($asks['confirm_date_order'] && (StatementDateParser::numericOrder($suggested->dateFormat) === 'dmy') !== $options->dayFirst) {
            $suggested = $suggested->withFormats(
                DateFormatGuesser::swapped($suggested->dateFormat) ?? $suggested->dateFormat,
                $suggested->decimalSeparator,
            );
        }

        if ($statement->closingDateGuess !== null) {
            $suggested = ColumnMapping::fromArray([...$suggested->toArray(), 'closingDate' => $statement->closingDateGuess->toDateString()]);
            // Without a year none of the dates can be read: that is the question.
            $misread = false;
        }

        $this->askForMapping($import, $probe, $suggested, [...$asks, ...($misread ? $this->unreadRowsMeta($statement) : [])]);

        return true;
    }

    /**
     * Whether a saved profile's day and month order may be an old guess nobody saw:
     * profiles saved before the order was asked for carry no mark, and one that
     * disagrees with the organization's country is worth asking about once.
     */
    private function dateOrderWasGuessed(BankImportProfile $profile, ParseOptions $options): bool
    {
        $order = StatementDateParser::numericOrder((string) $options->mapping?->dateFormat);

        return $order !== null
            && ! data_get($profile->mapping, 'dateFormatConfirmed', false)
            && ($order === 'dmy') !== $options->dayFirst;
    }

    /**
     * Pause at NeedsMapping, with the mapping to start from when there is one.
     *
     * @param  array<string, mixed>  $extra
     */
    private function askForMapping(BankStatementImport $import, StatementProbe $probe, ?ColumnMapping $suggested, array $extra): void
    {
        $import->forceFill([
            'status' => BankStatementImportStatus::NeedsMapping->value,
            'parse_meta' => [
                'headers' => $probe->headers,
                'sample_rows' => $probe->sampleRows,
                'header_signature' => $probe->headerSignature,
                'ai_unavailable' => false,
                ...($suggested !== null ? ['suggested_mapping' => $suggested->toArray()] : []),
                ...$extra,
            ],
        ])->save();
    }

    /**
     * @return array{unread_rows: list<array<string, mixed>>, unread_count: int}
     */
    private function unreadRowsMeta(ParsedStatement $statement): array
    {
        return [
            'unread_rows' => array_map(
                static fn (UnreadRow $row): array => $row->toArray(),
                array_slice($statement->unreadRows, 0, self::UNREAD_ROWS_KEPT),
            ),
            'unread_count' => count($statement->unreadRows),
        ];
    }

    /**
     * Our own parsers explain themselves; a library's error (a damaged Excel file,
     * say) names paths and internals, so the person gets plain words instead.
     */
    private function failureMessage(Throwable $e): string
    {
        if ($e::class === RuntimeException::class) {
            return $e->getMessage();
        }

        report($e);

        return __('This file could not be opened. Download it from your bank again, or try a CSV or OFX export.');
    }

    /**
     * Whether this import may use the AI layer: the operator turned it on (the
     * bound intelligence), the organization opted in (`banking.ai_import`) and
     * its two-factor requirement, if any, is met. Read from the import's own
     * organization when it runs: the processor (and its intelligence) may be
     * resolved before a queued job binds `current_company`. Otherwise the
     * deterministic path runs, as with AI switched off.
     */
    private function aiAllowed(BankStatementImport $import): bool
    {
        if (! $this->intelligence->isEnabled()) {
            return false;
        }

        $company = Company::query()->find($import->company_id);

        return $company !== null
            && $company->bankImportAiEnabled()
            && app(SensitiveFeatureGate::class)->allows(SensitiveFeature::Ai, $company);
    }

    /**
     * Replace any previously parsed lines (a re-parse with a corrected mapping) and
     * persist the normalized transactions, fingerprinted for dedup.
     */
    private function persistLines(BankStatementImport $import, ParsedStatement $statement): void
    {
        $import->lines()->delete();

        $accountId = (int) $import->account_id;

        foreach ($statement->transactions as $txn) {
            $fingerprint = StatementFingerprint::for(
                $accountId,
                $txn->date->toDateString(),
                $txn->amountCents,
                $txn->description,
                $txn->externalId,
            );

            BankStatementLine::query()->create([
                'bank_statement_import_id' => $import->id,
                'account_id' => $accountId,
                'txn_date' => $txn->date->toDateString(),
                'amount_cents' => $txn->amountCents,
                'description' => $txn->description,
                'check_number' => $txn->checkNumber,
                'external_id' => $txn->externalId,
                'fingerprint' => $fingerprint,
                'balance_cents' => $txn->balanceCents,
                'raw' => $txn->raw,
                'match_status' => StatementLineMatchStatus::Unmatched->value,
            ]);
        }
    }

    private function profileFor(BankStatementImport $import, ?string $headerSignature): ?BankImportProfile
    {
        if ($headerSignature === null) {
            return null;
        }

        $profile = BankImportProfile::query()
            ->where('header_signature', $headerSignature)
            ->where(fn ($q) => $q->whereNull('account_id')->orWhere('account_id', $import->account_id))
            ->latest('last_used_at')
            ->latest('id')
            ->first();

        if ($profile === null) {
            return null;
        }

        $profile->markUsed();
        $import->forceFill(['bank_import_profile_id' => $profile->id])->save();

        return $profile;
    }
}
