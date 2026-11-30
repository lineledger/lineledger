<?php

namespace App\Rules;

use App\Models\Company;
use App\Support\Storage\AttachmentQuota;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Refuses an upload that won't fit in the current organization's attachment
 * quota ({@see AttachmentQuota}). For a multi-file field, pass the field's name
 * and apply the rule to each file (`field.*`): the whole batch is measured, and
 * the message lands where the upload screens show per-file errors. With no
 * limit, or no organization in context, it passes;
 * AttachmentService::upload() checks again against the record's organization.
 */
class WithinAttachmentQuota implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param  string|null  $batchField  the multi-file field this file belongs to, or null for a single file
     */
    public function __construct(private readonly ?string $batchField = null) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $company = app()->bound('current_company') ? app('current_company') : null;

        if (! $company instanceof Company) {
            return;
        }

        $quota = app(AttachmentQuota::class);

        if ($quota->limitBytes($company) === null) {
            return;
        }

        $files = $this->batchField !== null ? Arr::wrap(data_get($this->data, $this->batchField)) : [$value];
        $bytes = array_sum(array_map(fn (mixed $file): int => $file instanceof UploadedFile ? (int) $file->getSize() : 0, $files));

        if (! $quota->allows($company, $bytes)) {
            $fail($quota->refusal($company));
        }
    }
}
