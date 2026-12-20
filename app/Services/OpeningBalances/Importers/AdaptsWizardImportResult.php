<?php

namespace App\Services\OpeningBalances\Importers;

use App\Services\Migration\ImportResult;

/**
 * The QuickBooks wizard's importers describe each preview row in their own
 * columns, which the wizard renders itself. The workspace's shared
 * <x-csv-import-modal> instead reads a `name` and an `action` per row, and the
 * success toast reads `summary.created`; this fills those in so the same
 * importer can drive both screens.
 */
trait AdaptsWizardImportResult
{
    /**
     * @param  callable(array<string, mixed>): string  $name
     */
    protected function forWorkspaceModal(ImportResult $result, callable $name): ImportResult
    {
        $rows = array_map(
            fn (array $row): array => ['name' => $name($row), 'action' => 'create'] + $row,
            $result->previewRows,
        );

        $summary = $result->summary;

        if (! $result->isDryRun && $result->isOk()) {
            $summary['created'] = count($rows);
        }

        return new ImportResult(
            isDryRun: $result->isDryRun,
            previewRows: $rows,
            errors: $result->errors,
            createdIds: $result->createdIds,
            summary: $summary,
            warnings: $result->warnings,
        );
    }
}
