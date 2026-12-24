<?php

namespace App\Services\Restore;

use App\Enums\Country;
use App\Models\User;
use App\Services\Backup\BackupTableRegistry;
use App\Services\Backup\JsonlTableWriter;
use App\Services\Restore\Exceptions\BundleValidationException;
use App\Support\Companies\NewCompanyCountries;
use App\Support\Currency;
use JsonException;
use ZipArchive;

/**
 * Reads a Phase 1 backup ZIP and produces the preview struct the restore UI
 * renders before the user confirms the import.
 *
 * Pure / read-only — does no DB writes. Throws `BundleValidationException`
 * for any condition that should outright reject the upload (unopenable ZIP,
 * missing/malformed manifest, schema-version mismatch, encrypted columns in an
 * encoding this version doesn't know). Soft conditions (app-version drift,
 * unknown tables, missing attachment files reported in the manifest, encrypted
 * values the source couldn't decrypt) surface as `warnings` so the UI can show
 * a yellow banner without blocking the restore.
 */
final class BundleInspector
{
    /** Most read of any one file: this runs in the upload's own request. */
    private const MAX_FILE_BYTES = 16 * 1024 * 1024;

    public function __construct(
        private readonly UserRemapBuilder $userRemap,
    ) {}

    /**
     * Open the ZIP at `$zipPath`, validate the manifest, and return a
     * preview struct for the UI + orchestrator.
     *
     * @return array{
     *     manifest: array<string, mixed>,
     *     company: array{name:string, slug:string, source_id:int},
     *     row_counts: array<string, int>,
     *     row_counts_by_group: array<string, int>,
     *     attachment_count: int,
     *     total_bytes: int,
     *     app_version_mismatch: bool,
     *     bundle_app_version: string,
     *     target_app_version: string,
     *     user_match_summary: array{matched:int, fallback:int, samples:array<int, array<string,mixed>>},
     *     warnings: list<string>,
     * }
     *
     * @throws BundleValidationException When the bundle is unreadable or rejected.
     */
    public function inspect(string $zipPath, User $importingUser, bool $fromConsole = false): array
    {
        $zip = new ZipArchive;
        $openResult = $zip->open($zipPath);

        if ($openResult !== true) {
            throw new BundleValidationException(
                __('Unable to open backup ZIP at :path (ZipArchive error code: :code).', ['path' => $zipPath, 'code' => $openResult])
            );
        }

        try {
            BundleExtractor::assertEntryCount($zip);

            // Tolerate a bundle that was extracted then re-zipped (e.g. by macOS
            // Finder, which nests everything under a wrapping folder + __MACOSX).
            $prefix = BundleLayout::rootPrefix($this->entryNames($zip));

            $manifest = $this->readManifest($zip, $prefix);

            $this->assertSchemaVersion($manifest);

            $warnings = [];

            // App version check — warn, do not refuse.
            $targetAppVersion = (string) config('version.app');
            $bundleAppVersion = (string) ($manifest['app_version'] ?? '');
            $appVersionMismatch = $bundleAppVersion !== $targetAppVersion;

            if ($appVersionMismatch) {
                $warnings[] = __('Bundle was created by app version :bundle; this instance is on version :current. Restore will proceed but be aware of behavioral differences.', [
                    'bundle' => $bundleAppVersion !== '' ? $bundleAppVersion : __('(unknown)'),
                    'current' => $targetAppVersion,
                ]);
            }

            // Cross-reference manifest tables against the registry. Unknown
            // tables (bundle has something we don't recognize) are a warning;
            // registry tables missing from the manifest are fine (just empty
            // in the source).
            $registryTables = $this->registryTablesByName();
            $manifestTables = is_array($manifest['tables'] ?? null) ? $manifest['tables'] : [];

            $rowCounts = [];
            $rowCountsByGroup = [];

            foreach ($manifestTables as $tableName => $tableMeta) {
                $rows = is_array($tableMeta) ? (int) ($tableMeta['rows'] ?? 0) : 0;
                $rowCounts[$tableName] = $rows;

                if (! isset($registryTables[$tableName])) {
                    $warnings[] = __("Bundle contains data for table ':table' which this instance does not recognize. It will be skipped.", [
                        'table' => $tableName,
                    ]);

                    continue;
                }

                $group = $registryTables[$tableName]['group'];
                $rowCountsByGroup[$group] = ($rowCountsByGroup[$group] ?? 0) + $rows;
            }

            array_push($warnings, ...$this->encryptedColumnWarnings($manifestTables));

            // Users + remap preview.
            $bundleUsers = $this->readUsers($zip, $prefix);
            $remap = $this->userRemap->build($bundleUsers, $importingUser, fromConsole: $fromConsole);

            $matched = 0;
            $fallback = 0;
            foreach ($remap['matches'] as $entry) {
                if ($entry['match'] === 'email') {
                    $matched++;
                } else {
                    $fallback++;
                }
            }

            $samples = array_slice($remap['matches'], 0, 5);

            // Company preview from data/companies.jsonl[0].
            $company = $this->readCompanyPreview($zip, $prefix);

            // Attachment file counts come straight from the manifest.
            $files = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];
            $attachmentCount = (int) ($files['count'] ?? 0);
            $totalBytes = (int) ($files['total_bytes'] ?? 0);
            $missingCount = (int) ($files['missing_count'] ?? 0);

            if ($missingCount > 0) {
                $warnings[] = trans_choice(':count attachment file was missing at export time and won’t be restorable.|:count attachment files were missing at export time and won’t be restorable.', $missingCount);
            }

            return [
                'manifest' => $manifest,
                'company' => $company,
                'row_counts' => $rowCounts,
                'row_counts_by_group' => $rowCountsByGroup,
                'attachment_count' => $attachmentCount,
                'total_bytes' => $totalBytes,
                'app_version_mismatch' => $appVersionMismatch,
                'bundle_app_version' => $bundleAppVersion,
                'target_app_version' => $targetAppVersion,
                'user_match_summary' => [
                    'matched' => $matched,
                    'fallback' => $fallback,
                    'samples' => $samples,
                ],
                'warnings' => $warnings,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * One file's contents, or false when the bundle doesn't have it. The read
     * itself is bounded: a ZIP can declare less than it holds.
     *
     * @throws BundleValidationException
     */
    private function readFile(ZipArchive $zip, string $name): string|false
    {
        $raw = $zip->getFromName($name, self::MAX_FILE_BYTES + 1);

        if ($raw !== false && strlen($raw) > self::MAX_FILE_BYTES) {
            throw BundleExtractor::tooLarge();
        }

        return $raw;
    }

    /**
     * Every archive-relative entry name in the ZIP, for root-prefix detection.
     *
     * @return list<string>
     */
    private function entryNames(ZipArchive $zip): array
    {
        $names = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            if ($name !== false) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(ZipArchive $zip, string $prefix): array
    {
        $raw = $this->readFile($zip, $prefix.'manifest.json');

        if ($raw === false) {
            throw new BundleValidationException(
                __('Bundle is missing manifest.json — this does not appear to be a LineLedger backup.')
            );
        }

        try {
            $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new BundleValidationException(
                __('Bundle manifest.json is not valid JSON: :error', ['error' => $e->getMessage()]),
                previous: $e,
            );
        }

        if (! is_array($manifest)) {
            throw new BundleValidationException(__('Bundle manifest.json did not decode to an object.'));
        }

        return $manifest;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function assertSchemaVersion(array $manifest): void
    {
        $targetSchema = (int) config('version.schema');
        $bundleSchema = $manifest['schema_version'] ?? null;

        if ($bundleSchema === null || ! is_int($bundleSchema)) {
            throw new BundleValidationException(
                __('Bundle manifest is missing schema_version; cannot verify compatibility.')
            );
        }

        if ($bundleSchema !== $targetSchema) {
            throw new BundleValidationException(__('Bundle schema version :bundle is incompatible with this instance (schema :instance).', ['bundle' => $bundleSchema, 'instance' => $targetSchema]));
        }
    }

    /**
     * Check how the bundle encodes its encrypted columns, and warn about values
     * the source instance could not decrypt when it made the backup (the writer
     * exported those as null, so they restore empty).
     *
     * A table entry without `encrypted_columns` comes from a bundle made before
     * the manifest recorded it, and holds plaintext like the current encoding.
     * Any encoding other than {@see JsonlTableWriter::ENCRYPTED_COLUMN_ENCODING}
     * is refused: restoring a newer format's ciphertext as if it were the value
     * would store something that decrypts to garbage.
     *
     * @param  array<string, mixed>  $manifestTables
     * @return list<string>
     *
     * @throws BundleValidationException
     */
    private function encryptedColumnWarnings(array $manifestTables): array
    {
        $warnings = [];

        foreach ($manifestTables as $tableName => $tableMeta) {
            if (! is_array($tableMeta) || ! array_key_exists('encrypted_columns', $tableMeta)) {
                continue;
            }

            $columns = $tableMeta['encrypted_columns'];

            if (! is_array($columns)) {
                throw $this->unknownEncryptedColumnEncoding();
            }

            foreach ($columns as $column => $meta) {
                if (! is_array($meta) || ($meta['encoding'] ?? null) !== JsonlTableWriter::ENCRYPTED_COLUMN_ENCODING) {
                    throw $this->unknownEncryptedColumnEncoding();
                }

                $unreadable = (int) ($meta['unreadable'] ?? 0);

                if ($unreadable > 0) {
                    $warnings[] = $this->unreadableWarning((string) $tableName, (string) $column, $unreadable);
                }
            }
        }

        return $warnings;
    }

    private function unknownEncryptedColumnEncoding(): BundleValidationException
    {
        return new BundleValidationException(
            __('This backup stores encrypted values in a format this version of LineLedger cannot read. Upgrade LineLedger, then try the restore again.')
        );
    }

    private function unreadableWarning(string $table, string $column, int $count): string
    {
        if ($table === 'employee_payroll_profiles' && $column === 'sin_encrypted') {
            return trans_choice(':count employee SIN could not be read when this backup was made, so that employee will be restored without a SIN. Re-enter it on their payroll profile.|:count employee SINs could not be read when this backup was made, so those employees will be restored without a SIN. Re-enter them on each payroll profile.', $count);
        }

        return trans_choice(':count encrypted value in :table could not be read when this backup was made, so it will be restored empty.|:count encrypted values in :table could not be read when this backup was made, so they will be restored empty.', $count, ['table' => $table]);
    }

    /**
     * @return array<int, array{id:int,email:string,name:string}>
     */
    private function readUsers(ZipArchive $zip, string $prefix): array
    {
        $raw = $this->readFile($zip, $prefix.'users.json');

        if ($raw === false) {
            // Empty users.json is unusual but not fatal — degrade gracefully.
            return [];
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new BundleValidationException(
                __('Bundle users.json is not valid JSON: :error', ['error' => $e->getMessage()]),
                previous: $e,
            );
        }

        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<int, array{id:int,email:string,name:string}> $decoded */
        return $decoded;
    }

    /**
     * @return array{name:string, slug:string, source_id:int}
     */
    private function readCompanyPreview(ZipArchive $zip, string $prefix): array
    {
        $raw = $this->readFile($zip, $prefix.'data/companies.jsonl');

        if ($raw === false) {
            throw new BundleValidationException(
                __('Bundle is missing data/companies.jsonl — cannot read source organization metadata.')
            );
        }

        $firstLine = strtok($raw, "\n");

        if ($firstLine === false || trim((string) $firstLine) === '') {
            throw new BundleValidationException(
                __('Bundle data/companies.jsonl is empty — no source organization row to restore.')
            );
        }

        try {
            $row = json_decode(trim((string) $firstLine), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new BundleValidationException(
                __('Bundle data/companies.jsonl first line is not valid JSON: :error', ['error' => $e->getMessage()]),
                previous: $e,
            );
        }

        if (! is_array($row)) {
            throw new BundleValidationException(
                __('Bundle data/companies.jsonl first line did not decode to an object.')
            );
        }

        // The restore writes the company row raw (no model events), so the
        // Company model's home-currency guard never runs; refuse here instead.
        $currencyCode = (string) ($row['currency_code'] ?? '');

        if ($currencyCode !== '' && ! Currency::isSelectable($currencyCode)) {
            throw new BundleValidationException(__('Bundle home currency :currency is not supported. Only two-decimal currencies can be restored.', ['currency' => $currencyCode]));
        }

        // The same countries the setup wizard offers. The inspection on upload
        // and the one the importer repeats both run this, so neither skips it.
        if (NewCompanyCountries::restricted()) {
            $country = Country::tryFrom(mb_strtoupper((string) ($row['address_country'] ?? '')));

            if ($country === null || ! NewCompanyCountries::allows($country)) {
                throw new BundleValidationException($country === null
                    ? __('This site creates organizations in: :countries. The organization in this backup has no country this site recognizes, so it can’t be restored here.', ['countries' => NewCompanyCountries::describe()])
                    : NewCompanyCountries::restoreRefusal($country));
            }
        }

        return [
            'name' => (string) ($row['name'] ?? ''),
            'slug' => (string) ($row['slug'] ?? ''),
            'source_id' => (int) ($row['id'] ?? 0),
        ];
    }

    /**
     * Index `BackupTableRegistry::tables()` by table name for O(1) lookups.
     *
     * @return array<string, array{table:string, model:class-string, group:string}>
     */
    private function registryTablesByName(): array
    {
        $byName = [];

        foreach (BackupTableRegistry::tables() as $entry) {
            $byName[$entry['table']] = $entry;
        }

        return $byName;
    }
}
