<?php

namespace App\Services\Deadlines\Suggestions;

use App\Enums\Country;
use App\Enums\DeadlineKind;
use App\Models\Company;
use App\Models\Deadline;
use App\Support\Tax\FilingProfile;
use Illuminate\Support\Collection;

/**
 * The deadlines an organization probably has, worked out from what LineLedger
 * knows about it (country, province or state, organization type, fiscal year,
 * payroll, sales-tax registration) plus the choices on the suggestions page.
 */
final class DeadlineSuggester
{
    /**
     * @return list<SuggestedDeadline>
     */
    public static function for(Company $company, SuggestionChoices $choices): array
    {
        $today = $company->currentDateTime()->startOfDay();

        return match ($company->jurisdiction ?? Country::Canada) {
            Country::Canada => CanadaCatalog::for($company, $choices, $today),
            Country::UnitedKingdom => UnitedKingdomCatalog::for($company, $choices, $today),
            Country::UnitedStates => UnitedStatesCatalog::for($company, $choices, $today),
        };
    }

    /**
     * Template keys the organization already has (archived ones included, so
     * an archived suggestion isn't offered again as new).
     *
     * @return list<string>
     */
    public static function addedKeys(): array
    {
        return Deadline::query()->whereNotNull('template_key')->pluck('template_key')->unique()->values()->all();
    }

    /**
     * The deadlines still running for a return the organization no longer files,
     * because its legal structure or charity registration has changed since they
     * were added, with the returns it does file now and the deadline each has.
     * Null when they agree. Only says so: the deadlines are the user's to change.
     *
     * @return array{outdated: Collection<int, Deadline>, applies: list<array{suggestion: SuggestedDeadline, deadline: ?Deadline}>}|null
     */
    public static function filingMismatch(Company $company): ?array
    {
        if ($company->jurisdiction !== Country::Canada) {
            return null;
        }

        $added = Deadline::query()->whereIn('template_key', CanadaCatalog::FILING_PROFILE_KEYS)->orderBy('id')->get();
        $fits = collect(self::for($company, new SuggestionChoices))
            ->filter(fn (SuggestedDeadline $s): bool => in_array($s->key, CanadaCatalog::FILING_PROFILE_KEYS, true));

        // Until a charity's number is on file, it may file either of these.
        $either = FilingProfile::for($company)->mayBeRegisteredCharity() ? ['ca.t3010', 'ca.t1044'] : [];

        $outdated = $added->filter(fn (Deadline $d): bool => $d->isLive()
            && ! in_array($d->template_key, $either, true)
            && ! $fits->contains('key', $d->template_key));

        if ($outdated->isEmpty()) {
            return null;
        }

        return [
            'outdated' => $outdated->values(),
            'applies' => $fits
                ->filter(fn (SuggestedDeadline $s): bool => $s->kind === DeadlineKind::File)
                ->map(fn (SuggestedDeadline $s): array => [
                    'suggestion' => $s,
                    'deadline' => $added->where('template_key', $s->key)->sortByDesc(fn (Deadline $d): bool => $d->isLive())->first(),
                ])
                ->values()
                ->all(),
        ];
    }
}
