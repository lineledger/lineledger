{{-- Links to the pages of the restored organization's scheduled work. Expects $restore and $works. --}}
<ul class="mt-1 list-disc ps-5">
    @foreach ($works as $work)
        <li>
            @if ($restore->company !== null)
                <flux:link :href="route($work->routeName(), ['company' => $restore->company->slug])" wire:navigate>{{ $work->label() }}</flux:link>
            @else
                {{ $work->label() }}
            @endif
        </li>
    @endforeach
</ul>
