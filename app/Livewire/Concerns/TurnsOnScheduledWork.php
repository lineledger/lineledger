<?php

namespace App\Livewire\Concerns;

use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\ScheduledWork;
use App\Livewire\Attributes\Requires;
use Flux\Flux;

/**
 * For the page that lists one kind of scheduled work: turns it on again in a
 * restored copy, where it starts out paused. It is on or off for the whole
 * organization, so it takes permission to change the organization's settings.
 * The page shows the notice with `<x-paused-scheduled-work>`.
 */
trait TurnsOnScheduledWork
{
    abstract protected function scheduledWork(): ScheduledWork;

    #[Requires(Activity::CompanySettings, PermissionAction::Modify)]
    public function turnOnScheduledWork(): void
    {
        $work = $this->scheduledWork();

        $this->company->setPausedScheduledWork(array_values(array_filter(
            $this->company->pausedScheduledWork(),
            static fn (ScheduledWork $paused): bool => $paused !== $work,
        )));

        Flux::toast(variant: 'success', text: __('Turned on.'));
    }
}
