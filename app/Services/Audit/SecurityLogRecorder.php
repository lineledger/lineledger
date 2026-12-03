<?php

namespace App\Services\Audit;

use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\Membership;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Writes the security log. A row is filed under the organization the event
 * happened in, which the caller names: never the one the person happened to
 * open last, or an organization would read another's events and somebody could
 * keep theirs out of sight by opening a different one first.
 *
 * An event about the person's account (a sign-in, a password change) belongs to
 * no organization. It is filed under theirs when they are in exactly one, so
 * its owner still sees it, and under none otherwise.
 */
class SecurityLogRecorder
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function record(
        SecurityEvent $event,
        ?User $user = null,
        ?string $attemptedEmail = null,
        ?array $metadata = null,
        ?Company $company = null,
    ): SecurityLog {
        $request = $this->currentRequest();

        return SecurityLog::query()->create([
            'recorded_at' => now()->format('Y-m-d H:i:s.u'),
            'user_id' => $user?->id,
            'attempted_email' => $attemptedEmail,
            'company_id' => $company !== null ? $company->id : $this->accountCompanyId($event, $user),
            'event' => $event->value,
            'ip_address' => $request?->ip(),
            'user_agent' => $request === null ? null : mb_substr((string) $request->userAgent(), 0, 512),
            'metadata' => $metadata,
        ]);
    }

    private function accountCompanyId(SecurityEvent $event, ?User $user): ?int
    {
        if ($user === null || ! $event->isAccount()) {
            return null;
        }

        $companyIds = Membership::query()->where('user_id', $user->getKey())->limit(2)->pluck('company_id');

        return $companyIds->count() === 1 ? (int) $companyIds->first() : null;
    }

    protected function currentRequest(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');

        return $request instanceof Request ? $request : null;
    }
}
