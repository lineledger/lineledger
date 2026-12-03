<?php

namespace App\Services\Restore;

use App\Services\Restore\Exceptions\BundleValidationException;
use Illuminate\Support\Facades\Schema;

/**
 * Holds bundle rows to the shape the exporter writes. Rows are inserted with
 * `DB::table()`, which takes any key as a column name, and anyone who can
 * restore can edit the ZIP first (the manifest's hashes are in the same ZIP).
 * The remapping in {@see RowTransformer} works on exact column names and whole
 * numbers; the database matches names in any case and coerces `12.0`, `true`
 * or `' 12'` to a number. A row spelled differently would keep a source id
 * that names another organization's row here, so it fails the restore instead.
 */
final class BundleRowGuard
{
    /** @var array<string, array<string, true>> table => its columns, as the schema spells them */
    private array $columns = [];

    /**
     * Every key is one of the table's columns, spelled exactly as the schema
     * spells it.
     *
     * @param  array<array-key, mixed>  $row
     *
     * @throws BundleValidationException
     */
    public function assertColumns(string $table, array $row): void
    {
        foreach (array_keys($row) as $column) {
            if (! $this->hasColumn($table, (string) $column)) {
                throw new BundleValidationException(sprintf(
                    'The backup is damaged: table %s has no column "%s".',
                    $table,
                    mb_substr((string) $column, 0, 64),
                ));
            }
        }
    }

    public function hasColumn(string $table, string $column): bool
    {
        $this->columns[$table] ??= array_fill_keys(Schema::getColumnListing($table), true);

        return isset($this->columns[$table][$column]);
    }

    /**
     * A reference value as a whole number, or null. The exporter only writes
     * integers; a digit string is accepted from drivers that return them.
     *
     * @throws BundleValidationException
     */
    public static function id(string $table, string $column, mixed $value): ?int
    {
        if ($value === null || is_int($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            return (int) $value;
        }

        throw new BundleValidationException(sprintf(
            'The backup is damaged: %s.%s is not a whole number.',
            $table,
            $column,
        ));
    }

    /**
     * A polymorphic type column's value: null, one of this app's model classes,
     * or a plain lower-case tag (`qbd_import`). Eloquent builds whatever class
     * the column names, so nothing else may be stored.
     *
     * @throws BundleValidationException
     */
    public static function morphType(string $table, string $column, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (is_string($value)
            && preg_match('/\A(?:App\\\\Models(?:\\\\[A-Z][A-Za-z0-9]*)+|[a-z0-9_]+)\z/', $value) === 1) {
            return $value;
        }

        throw new BundleValidationException(sprintf(
            'The backup is damaged: %s.%s is not a record type.',
            $table,
            $column,
        ));
    }
}
