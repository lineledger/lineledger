@props(['company', 'work'])

{{-- Shown while a restored copy has this kind of scheduled work paused (App\Enums\ScheduledWork).
     The slot says what to do about it: the button that turns it on, or a link to the page that has it. --}}
@if ($company->pausesScheduledWork($work))
    <flux:callout variant="warning" icon="pause-circle" class="mb-6" data-test="paused-scheduled-work">
        <flux:callout.heading>{{ __('Paused in this copy') }}</flux:callout.heading>
        <flux:callout.text>{{ $work->pausedNotice() }}</flux:callout.text>
        @if (trim((string) $slot) !== '')
            <div class="mt-2">{{ $slot }}</div>
        @else
            <flux:callout.text>{{ __('Ask someone who can change this organization’s settings to turn them on.') }}</flux:callout.text>
        @endif
    </flux:callout>
@endif
