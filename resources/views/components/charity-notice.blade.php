@props(['company', 'always' => false])

{{-- What to change for an organization that looks like a charity but isn't set up as a registered one;
     with `always`, for any that isn't one (the pages of receipts it already has). --}}
@php($profile = \App\Support\Tax\FilingProfile::for($company))
@php($notice = $always ? $profile->whyNotRegisteredCharity() : $profile->charityNotice())

@if ($notice !== null)
    <flux:callout variant="warning" icon="exclamation-triangle" {{ $attributes }} data-test="charity-notice">
        <flux:callout.text>
            {{ $notice }}
            @reaches('companies.edit')
            <flux:link :href="route('companies.edit', ['company' => $company->slug])" wire:navigate>{{ __('Organization settings') }}</flux:link>
            @endreaches
        </flux:callout.text>
    </flux:callout>
@endif
