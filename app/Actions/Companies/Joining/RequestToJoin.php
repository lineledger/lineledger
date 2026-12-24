<?php

namespace App\Actions\Companies\Joining;

use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyJoinRequest;
use App\Models\User;
use App\Notifications\Companies\JoinRequestReceived;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Sso\JoinableCompanies;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Ask to join an organization that accepts the person's email domain. Nothing
 * is granted; the owner is emailed, and someone who may invite people answers
 * under Settings → Users and roles. Asking again while waiting changes nothing,
 * and someone declined needs an invitation instead.
 */
class RequestToJoin
{
    /** Withdrawing and asking again emails the owner each time. */
    private const int PER_HOUR = 5;

    public function __construct(private readonly SecurityLogRecorder $recorder) {}

    /**
     * @throws ValidationException when they can't ask to join it
     */
    public function handle(User $user, int $companyId): CompanyJoinRequest
    {
        $company = JoinableCompanies::for($user)->firstWhere('id', $companyId);

        if (! $company instanceof Company) {
            throw self::refused(__('You can’t ask to join this organization.'));
        }

        $existing = CompanyJoinRequest::query()->where('company_id', $company->id)->where('user_id', $user->id)->first();

        if ($existing !== null) {
            return $existing->isDeclined()
                ? throw self::refused(__('Your request was declined. Ask the organization to invite you.'))
                : $existing;
        }

        $key = 'join-request:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            throw self::refused(__('Too many requests in a short time. Try again in an hour.'));
        }

        RateLimiter::hit($key, 3600);

        // Finds the other row when two clicks arrive at once.
        $request = CompanyJoinRequest::query()->createOrFirst(['company_id' => $company->id, 'user_id' => $user->id]);

        if ($request->wasRecentlyCreated) {
            $company->owner()?->notify(new JoinRequestReceived($company, $user));

            $this->recorder->record(SecurityEvent::CompanyJoinRequested, $user, metadata: [
                'company_id' => $company->id,
            ], company: $company);
        }

        return $request;
    }

    private static function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['join' => [$message]]);
    }
}
