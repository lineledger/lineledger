<?php

namespace App\Actions\Companies;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\CompanyBackup;
use App\Models\CompanyRestore;
use App\Services\Backup\BackupTableRegistry;
use App\Support\Storage\StorageDisks;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Permanently destroy an already-soft-deleted company: every row it owns and
 * every file on disk. Irreversible — only the site admin portal calls this,
 * only on a trashed company, and only behind a type-the-exact-name confirmation.
 *
 * Rows are deleted table by table rather than left to the database cascade.
 * Most company_id foreign keys do cascade, but ~60 intra-company references are
 * RESTRICT/NO ACTION (journal_lines.account_id, invoices.contact_id, …), and
 * neither MySQL nor SQLite guarantees it deletes a cascade's children before it
 * checks those — so `forceDelete()` alone fails on a company with any data.
 *
 * The order comes from {@see BackupTableRegistry::tables()}, which is a
 * topological FK order for *inserts*; reversing it is therefore safe for
 * deletes, and an arch test guarantees every company-scoped table is registered
 * there (or in excludedTables()), so a new table is covered automatically.
 */
class PurgeCompany
{
    /**
     * Company-scoped tables deliberately left behind. All three are nullOnDelete
     * so the rows survive with a null company_id: the purge must not be able to
     * erase the audit trail of itself, nor a user's support history. A restore's
     * row stays, but not the backup it was restored from, if that is still here.
     *
     * @var list<string>
     */
    private const PRESERVED_TABLES = [
        'security_logs',
        'company_restores',
        'support_tickets',
    ];

    /**
     * Tables guarded by a BEFORE DELETE trigger that raises on any direct
     * DELETE (the hash-chained accounting audit log). MySQL does not fire
     * triggers for foreign-key cascades, so leaving these to the cascade from
     * the companies row is what lets a purge erase them — and only a purge,
     * which is the point of the trigger.
     *
     * @var list<string>
     */
    private const CASCADE_ONLY_TABLES = [
        'accounting_audit_logs',
    ];

    /**
     * The organization is gone once its rows are, whatever the storage answers:
     * a file it refuses to delete is reported, never thrown, so whoever called
     * can still record the purge.
     *
     * @return list<string> the files left behind, as `disk:path`
     */
    public function handle(Company $company): array
    {
        $companyId = $company->id;

        // Collect every path before the rows go.
        $attachments = Attachment::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->get(['disk', 'path'])
            ->map(fn (Attachment $a): array => ['disk' => $a->disk ?: 'local', 'path' => (string) $a->path])
            // Only this organization's own files, on a disk that exists here.
            ->filter(fn (array $a): bool => Attachment::ownsPath($companyId, $a['path'])
                && is_array(config('filesystems.disks.'.$a['disk'])))
            ->values()
            ->all();

        $backups = CompanyBackup::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNotNull('file_path')
            ->get(['disk', 'file_path'])
            ->map(fn (CompanyBackup $b): array => ['disk' => $b->storageDisk(), 'path' => (string) $b->file_path])
            ->all();

        $restores = CompanyRestore::query()
            ->where('company_id', $companyId)
            ->whereNotNull('file_path')
            ->pluck('id');

        $logoPaths = array_values(array_filter([$company->logo_path, $company->document_logo_path]));

        DB::transaction(function () use ($company, $companyId) {
            foreach ($this->purgeOrder() as $table) {
                // Line tables (invoice_lines, journal_lines, …) carry no
                // company_id — they cascade from the parent document, which the
                // reverse order deletes immediately after. Filtering on a column
                // that isn't there is a hard error on MySQL and, unhelpfully, a
                // silent no-op on SQLite.
                if (! Schema::hasColumn($table, 'company_id')) {
                    continue;
                }

                DB::table($table)->where('company_id', $companyId)->delete();
            }

            $company->forceDelete();
        });

        // Only once the delete has committed: a rolled-back purge must not have
        // already destroyed the files of a company that still exists.
        $left = [];
        $delete = function (string $file, Closure $delete) use (&$left): void {
            try {
                // `false`: refused by a disk that doesn't throw (the local ones).
                if ($delete() !== false) {
                    return;
                }

                $left[$file] = 'the storage refused';
            } catch (Throwable $e) {
                $left[$file] = $e->getMessage();
            }
        };

        foreach ($attachments as ['disk' => $disk, 'path' => $path]) {
            $delete("{$disk}:{$path}", fn (): bool => Storage::disk($disk)->delete($path));
        }

        // Sweep the company's upload tree for anything the rows didn't name.
        // Every disk the rows referenced gets swept, plus the one currently
        // configured — a deployment that switched to object storage still has
        // the pre-switch tree sitting on the local disk.
        $sweepDisks = array_unique(array_merge(
            array_column($attachments, 'disk'),
            [StorageDisks::attachments()],
        ));

        foreach ($sweepDisks as $disk) {
            $delete("{$disk}:attachments/{$companyId}/", fn (): bool => Storage::disk($disk)->deleteDirectory('attachments/'.$companyId));
        }

        foreach ($backups as ['disk' => $disk, 'path' => $path]) {
            $delete("{$disk}:{$path}", fn (): bool => Storage::disk($disk)->delete($path));
        }

        foreach ($logoPaths as $path) {
            $delete(StorageDisks::logos().':'.$path, fn (): bool => $company->deleteLogoFile($path));
        }

        // The organization's whole books, as uploaded to restore it. The daily
        // backups:prune-expired tries these again.
        foreach (CompanyRestore::query()->findMany($restores) as $restore) {
            $delete($restore->storageDisk().':'.$restore->file_path, fn (): bool => $restore->discardUpload());
        }

        if ($left !== []) {
            report(new RuntimeException(sprintf(
                'Organization #%d was purged, but %d of its files could not be deleted from storage. Delete them by hand: %s',
                $companyId,
                count($left),
                implode('; ', array_map(static fn (string $file, string $why): string => "{$file} ({$why})", array_keys($left), $left)),
            )));
        }

        return array_keys($left);
    }

    /**
     * Every company-scoped table, children before parents.
     *
     * @return list<string>
     */
    private function purgeOrder(): array
    {
        $excluded = array_diff(
            array_column(BackupTableRegistry::excludedTables(), 'table'),
            self::PRESERVED_TABLES,
        );

        // The excluded tables are leaves that only reference core tables, which
        // the registry pass deletes after them.
        $order = array_values($excluded);

        // Registry order is parents-first for inserts, so reverse it. 'companies'
        // heads that list and is force-deleted separately.
        $registry = array_column(BackupTableRegistry::tables(), 'table');
        $registry = array_values(array_diff($registry, ['companies'], self::CASCADE_ONLY_TABLES));

        return array_values(array_diff(array_merge($order, array_reverse($registry)), self::CASCADE_ONLY_TABLES));
    }
}
