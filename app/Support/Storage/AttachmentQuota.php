<?php

namespace App\Support\Storage;

use App\Models\Attachment;
use App\Models\Company;
use App\Rules\WithinAttachmentQuota;
use App\Services\AttachmentService;
use Illuminate\Support\Number;

/**
 * The per-organization limit on attachment storage
 * (`filesystems.attachment_quota_mb`, ATTACHMENT_QUOTA_MB). Off by default.
 *
 * When a limit is set, an upload that won't fit is refused when it's validated
 * ({@see WithinAttachmentQuota}, part of
 * {@see AttachmentService::uploadRules()}) and again, as a backstop, when it's
 * stored ({@see AttachmentService::upload()}). Usage is the sum of the
 * organization's attachment sizes as recorded at upload, so deleting files
 * frees space at once.
 *
 * Resolved from the container, so a deployment can bind a subclass with its
 * own limit per organization.
 */
class AttachmentQuota
{
    /** The limit in bytes, or null when there is none. */
    public function limitBytes(Company|int $company): ?int
    {
        $megabytes = (int) config('filesystems.attachment_quota_mb', 0);

        return $megabytes > 0 ? $megabytes * 1024 * 1024 : null;
    }

    public function usedBytes(Company|int $company): int
    {
        return (int) Attachment::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company instanceof Company ? $company->id : $company)
            ->sum('size_bytes');
    }

    /** Would $bytes more still fit? Always true without a limit. */
    public function allows(Company|int $company, int $bytes): bool
    {
        $limit = $this->limitBytes($company);

        return $limit === null || $this->usedBytes($company) + max(0, $bytes) <= $limit;
    }

    /** "1.2 GB of 2 GB used", or null without a limit. */
    public function usageSummary(Company|int $company): ?string
    {
        $limit = $this->limitBytes($company);

        if ($limit === null) {
            return null;
        }

        return __(':used of :limit used', ['used' => self::format($this->usedBytes($company)), 'limit' => self::format($limit)]);
    }

    /** Why an upload was refused, with the organization's usage. */
    public function refusal(Company|int $company): string
    {
        return __('Not enough file storage left for this organization (:usage). Delete files you no longer need, or upload smaller ones.', [
            'usage' => (string) $this->usageSummary($company),
        ]);
    }

    /** Bytes as "1.2 GB", in base-1024 units. */
    public static function format(int $bytes): string
    {
        return Number::fileSize($bytes, maxPrecision: 1);
    }
}
