<?php

namespace App\Actions\Portal;

use App\Contracts\CompanyAccess;
use App\Enums\Activity;
use App\Enums\EstimateResponse;
use App\Enums\EstimateStatus;
use App\Enums\PermissionAction;
use App\Exceptions\EditLocks\EditLockLostException;
use App\Exceptions\EditLocks\RecordEditLockedException;
use App\Models\Company;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\User;
use App\Notifications\Sales\EstimateAnsweredNotification;
use App\Services\EditLocks\EditLockManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * A customer accepts or rejects an estimate through the link it was emailed
 * with. Holding the link is the authorization; it answers for that one
 * estimate, once, while the estimate is still pending.
 *
 * What they answer must be what they saw: the answer is refused while staff
 * have the estimate open to edit, and if it was opened or changed since the
 * page loaded.
 *
 * Staff are emailed as soon as it is recorded.
 */
final class RespondToEstimate
{
    public function __construct(
        private readonly EditLockManager $locks,
        private readonly CompanyAccess $access,
    ) {}

    /**
     * Whether the estimate can be answered now.
     */
    public function accepts(Company $company, EstimateEmail $email): bool
    {
        return $email->estimate !== null
            && ! $email->linkExpired()
            && $email->estimate->effectiveStatus() === EstimateStatus::Pending
            && ! $this->access->isReadOnly($company);
    }

    /**
     * @param  ?string  $seenVersion  The estimate's edit-lock version when the page loaded.
     * @param  int  $seenAtMs  When the page loaded.
     * @param  int  $seenTotalCents  The total the page showed.
     *
     * @throws ValidationException under `response` when the answer can't be taken
     */
    public function handle(
        Company $company,
        EstimateEmail $email,
        EstimateResponse $response,
        string $name,
        ?string $note,
        ?string $seenVersion,
        int $seenAtMs,
        int $seenTotalCents,
    ): void {
        if (! $this->accepts($company, $email)) {
            $this->refuse(__('This estimate can no longer be answered online. Please contact :company.', ['company' => $company->brandDisplayName()]));
        }

        $estimate = $email->estimate;

        // The edit lock catches any change; the total holds even where an
        // installation has switched edit locks off.
        if ($estimate->total_cents !== $seenTotalCents) {
            $this->refuseAsChanged();
        }

        try {
            $this->locks->guardWriteAtVersion(
                $estimate,
                null,
                $seenVersion,
                fn () => $this->record($company, $estimate, $email, $response, $name, $note),
                $seenAtMs,
            );
        } catch (RecordEditLockedException) {
            $this->refuse(__(':company is updating this estimate right now. Please try again in a few minutes.', ['company' => $company->brandDisplayName()]));
        } catch (EditLockLostException) {
            $this->refuseAsChanged();
        }

        // The answer is saved by now and stands, even if the email can't be sent.
        rescue(fn () => Notification::send($this->staffToTell($company, $email), new EstimateAnsweredNotification($email, $company)));
    }

    /**
     * Whoever sent the email the customer answered, or the owners when that
     * person has left, is disabled or may no longer see estimates.
     *
     * @return Collection<int, User>
     */
    private function staffToTell(Company $company, EstimateEmail $email): Collection
    {
        $active = $company->members()->get()->reject(fn (User $user): bool => $user->isDisabled());

        $sender = $active->filter(fn (User $user): bool => $user->id === $email->user_id
            && $user->permissions($company)->allows(Activity::Estimates, PermissionAction::View));

        return $sender->isNotEmpty()
            ? $sender->values()
            : $active->filter(fn (User $user): bool => $user->ownsCompany($company))->values();
    }

    private function record(Company $company, Estimate $estimate, EstimateEmail $email, EstimateResponse $response, string $name, ?string $note): void
    {
        DB::transaction(function () use ($company, $estimate, $email, $response, $name, $note): void {
            // Conditional, so of two answers at once only the first counts.
            $answered = Estimate::query()
                ->whereKey($estimate->id)
                ->where('company_id', $company->id)
                ->where('status', EstimateStatus::Pending->value)
                ->update(['status' => $response->status()->value]);

            if ($answered === 0) {
                $this->refuse(__('This estimate has already been answered.'));
            }

            $email->update([
                'response' => $response,
                'responded_at' => CarbonImmutable::now(),
                'responder_name' => $name,
                'response_note' => filled($note) ? trim((string) $note) : null,
                'response_total_cents' => $estimate->total_cents,
            ]);
        });

        $estimate->refresh();
    }

    private function refuseAsChanged(): never
    {
        $this->refuse(__('This estimate was opened or changed after you loaded this page. Reload it to see the latest version before answering.'));
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['response' => $message]);
    }
}
