<?php

namespace App\Services\Migration;

/**
 * Outcome of either a preview() or commit() run.
 *
 * In preview mode, callers should inspect $errors and $previewRows to surface
 * issues to the user before they hit "Commit". In commit mode, $createdIds
 * and $summary describe what landed.
 */
final class ImportResult
{
    /**
     * @param  list<array<string, mixed>>  $previewRows
     * @param  list<array{row:int, message:string}>  $errors
     * @param  list<int>  $createdIds
     * @param  array<string, mixed>  $summary
     * @param  list<string>  $warnings  What to look at before importing: how something that could mean two things was read, or rows left out. They don't stop the import.
     * @param  ?string  $conflict  Why a transaction history looks like it is in the books already ({@see ImportedHistory::conflict()}). Nothing is imported until the person confirms.
     */
    public function __construct(
        public readonly bool $isDryRun,
        public readonly array $previewRows,
        public readonly array $errors,
        public readonly array $createdIds = [],
        public readonly array $summary = [],
        public readonly array $warnings = [],
        public readonly ?string $conflict = null,
    ) {}

    public function isOk(): bool
    {
        return $this->errors === [];
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    public function rowCount(): int
    {
        return count($this->previewRows);
    }
}
