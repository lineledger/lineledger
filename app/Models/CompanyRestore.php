<?php

namespace App\Models;

use App\Enums\CompanyRestoreStatus;
use App\Enums\ScheduledWork;
use App\Services\Restore\CopiedSchedules;
use App\Services\Restore\OlderBundleCorrections;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

// NOTE: No BelongsToCompany trait — restore rows exist before the Company they create.
/**
 * Static analysis can't see through `casts()` to the enum, and without this it
 * reads `$status` as a plain string — which makes the strict `in_array()` gate
 * in CompanyImporter::import() look permanently false and the restore itself
 * dead code.
 *
 * @property CompanyRestoreStatus $status
 * @property bool $from_console started from the command line (backup:import), not in the app
 * @property string|null $disk
 * @property string|null $file_path
 * @property array<string, mixed>|null $step_results
 */
#[Fillable([
    'requested_by_user_id', 'from_console', 'company_id', 'status', 'file_path', 'disk',
    'file_size_bytes', 'sha256', 'manifest_data', 'step_results',
    'error_message', 'started_at', 'completed_at',
])]
class CompanyRestore extends Model
{
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['from_console' => false];

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * The disk the uploaded bundle was staged on. Rows created before bundles
     * could live on object storage carry no value and are on the local disk.
     */
    public function storageDisk(): string
    {
        return $this->disk ?: 'local';
    }

    /**
     * Delete the staged bundle. Only ever a file staged for a restore: a row
     * made by hand can point at a backup, which isn't the restore's to delete.
     * The row forgets the file only once it is gone, so a delete the disk
     * refused is tried again by the next `backups:prune-expired`.
     *
     * @return bool false when the disk refused; one that throws (S3) throws here too
     */
    public function discardUpload(): bool
    {
        if ($this->file_path === null || ! str_starts_with($this->file_path, 'restores/')) {
            return true;
        }

        $disk = Storage::disk($this->storageDisk());

        if (! $disk->delete($this->file_path) && $disk->exists($this->file_path)) {
            return false;
        }

        return $this->forceFill(['file_path' => null])->save();
    }

    /**
     * The corrections to older data ({@see OlderBundleCorrections}) that were
     * not made, as commands. The next `app:upgrade` makes them.
     *
     * @return list<string>
     */
    public function failedCorrections(): array
    {
        return array_column(
            array_filter($this->step_results['_corrections'] ?? [], static fn (array $step): bool => ! $step['ok']),
            'command',
        );
    }

    /**
     * What the restore paused in the copy ({@see CopiedSchedules}).
     *
     * @return list<ScheduledWork>
     */
    public function pausedScheduledWork(): array
    {
        return ScheduledWork::fromStored($this->step_results['_schedules']['paused'] ?? []);
    }

    /**
     * What runs on its own in the new organization from now on.
     *
     * @return list<ScheduledWork>
     */
    public function liveScheduledWork(): array
    {
        return ScheduledWork::fromStored($this->step_results['_schedules']['live'] ?? []);
    }

    /**
     * Whether the person who restored it has something to read before going on.
     */
    public function hasNotes(): bool
    {
        return $this->pausedScheduledWork() !== [] || $this->liveScheduledWork() !== [] || $this->failedCorrections() !== [];
    }

    public function isComplete(): bool
    {
        return $this->status === CompanyRestoreStatus::Completed;
    }

    public function isFailed(): bool
    {
        return $this->status === CompanyRestoreStatus::Failed;
    }

    public function isInFlight(): bool
    {
        return in_array($this->status, [
            CompanyRestoreStatus::Pending,
            CompanyRestoreStatus::Inspecting,
            CompanyRestoreStatus::Running,
        ], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_console' => 'boolean',
            'status' => CompanyRestoreStatus::class,
            'manifest_data' => 'array',
            'step_results' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'file_size_bytes' => 'integer',
        ];
    }
}
