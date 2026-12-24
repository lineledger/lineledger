<?php

namespace App\Actions\Companies\Joining;

use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyJoinRequest;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;

/**
 * Turn down someone who asked to join. They can't ask again, but can still be
 * invited. Authorization (Invitations: Create) is the caller's job.
 */
class DeclineJoinRequest
{
    public function __construct(private readonly SecurityLogRecorder $recorder) {}

    public function handle(Company $company, User $actor, CompanyJoinRequest $request): void
    {
        abort_unless($request->company_id === $company->id, 404);

        // Only while it waits: it may have been withdrawn or answered meanwhile.
        $declined = CompanyJoinRequest::query()
            ->pending()
            ->whereKey($request->getKey())
            ->update(['declined_at' => now(), 'declined_by_user_id' => $actor->id]);

        if ($declined === 0) {
            return;
        }

        $this->recorder->record(SecurityEvent::CompanyJoinRequestDeclined, $actor, metadata: [
            'company_id' => $company->id,
            'target_user_id' => $request->user_id,
            'target_user_email' => $request->user?->email,
        ], company: $company);
    }
}
