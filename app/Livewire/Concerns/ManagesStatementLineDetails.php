<?php

namespace App\Livewire\Concerns;

use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Models\BankStatementLine;
use App\Models\Classification;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;

/**
 * Host side of a bank line's class picker and description on the import wizard
 * and the For Review feed. Both are kept on the line as they change
 * (suggested_class_id, memo), so a reload, a draft or the import sees them.
 *
 * The page needs `public Company $company`.
 */
trait ManagesStatementLineDetails
{
    use TracksKeyedArrayUpdates;

    /** As long as a description may be: a line of text, not a note. */
    public const int MEMO_LENGTH = 255;

    /** @var array<int, int|string> lineId => class id, '' for none; empty while the organization doesn't track classes */
    public array $lineClass = [];

    abstract protected function statementLineForDetails(int $lineId): ?BankStatementLine;

    /** Pages refresh whatever they cache off the line here. */
    protected function afterLineDetailsChanged(BankStatementLine $line): void {}

    #[Computed]
    public function tracksClasses(): bool
    {
        return (bool) $this->company->features_classes;
    }

    /**
     * Active classes, and any inactive one a line on the page still has, so the
     * picker shows what would be posted ({@see self::classOptionsFor()}).
     *
     * @return Collection<int, Classification>
     */
    #[Computed]
    public function classOptions(): Collection
    {
        $chosen = array_values(array_unique(array_filter(array_map('intval', $this->lineClass))));

        return Classification::query()
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $chosen))
            ->orderBy('name')
            ->get(['id', 'name', 'is_active']);
    }

    /**
     * @return Collection<int, Classification>
     */
    public function classOptionsFor(int|string|null $classId): Collection
    {
        return $this->classOptions->filter(fn (Classification $class): bool => $class->is_active || $class->id === (int) $classId)->values();
    }

    protected function seedLineClass(BankStatementLine $line): void
    {
        if ($this->tracksClasses) {
            $this->lineClass[$line->id] = $line->suggested_class_id ?? '';
        }
    }

    public function lineClassId(BankStatementLine $line): ?int
    {
        if (! $this->tracksClasses) {
            return null;
        }

        return ((int) ($this->lineClass[$line->id] ?? $line->suggested_class_id)) ?: null;
    }

    public function lineClassName(BankStatementLine $line): string
    {
        $classId = $this->lineClassId($line);

        return $classId === null ? '' : (string) $this->classOptions->firstWhere('id', $classId)?->name;
    }

    public function updatingLineClass(mixed $value, int|string|null $key = null): void
    {
        if ($key === null) {
            $this->rememberChangedKeys('lineClass', $value);
        }
    }

    public function updatedLineClass(mixed $value, int|string|null $key = null): void
    {
        $this->authorizeStatementLineChange();

        foreach ($this->updatedKeys('lineClass', $key) as $lineId) {
            $this->applyLineClass((int) $lineId);
        }
    }

    private function applyLineClass(int $lineId): void
    {
        $line = $this->statementLineForDetails($lineId);

        if ($line === null) {
            return;
        }

        $classId = ((int) ($this->lineClass[$lineId] ?? 0)) ?: null;

        // The id comes from the browser: one that isn't the organization's is
        // dropped, and the line keeps the class it had.
        if ($classId === null || Classification::query()->whereKey($classId)->exists()) {
            $line->forceFill(['suggested_class_id' => $classId])->save();
        }

        $this->seedLineClass($line);
        unset($this->classOptions);
        $this->afterLineDetailsChanged($line);
    }

    /**
     * The description to post with the line. Left empty, or the same as the
     * bank's, the bank's own is posted.
     */
    #[Requires(null, [PermissionAction::Modify, PermissionAction::Create])]
    public function saveLineMemo(int $lineId, string $memo): void
    {
        $this->authorizeStatementLineChange();
        $line = $this->statementLineForDetails($lineId);

        if ($line === null) {
            return;
        }

        $memo = trim(mb_substr(trim($memo), 0, self::MEMO_LENGTH));
        $line->forceFill(['memo' => $memo === '' || $memo === trim((string) $line->description) ? null : $memo])->save();

        $this->afterLineDetailsChanged($line);
    }
}
