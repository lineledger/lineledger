<x-layouts::auth :title="$problem->title()">
    <div class="flex flex-col gap-4" data-test="api-problem">
        <div>
            <flux:text class="text-xs uppercase tracking-wide text-muted-foreground">{{ __('API problem type') }}</flux:text>
            <flux:heading size="xl" level="1">{{ $problem->title() }}</flux:heading>
        </div>

        <flux:text>{{ $problem->description() }}</flux:text>

        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
            <dt class="text-muted-foreground">{{ __('Usual status') }}</dt>
            <dd><code>{{ $problem->status() }}</code></dd>
            <dt class="text-muted-foreground">type</dt>
            <dd class="break-all"><code>{{ $typeUri }}</code></dd>
        </dl>

        <flux:text class="text-sm">
            {{ __('Every LineLedger API error is an RFC 9457 problem object with type, title, status and detail, plus message (the same text as detail). Compare type, not the wording of detail.') }}
        </flux:text>

        <details class="text-sm">
            <summary class="cursor-pointer">{{ __('Other problem types') }}</summary>
            <ul class="mt-2 space-y-1">
                @foreach ($others as $other)
                    <li><a class="underline" href="{{ route('docs.api.problem', ['problem' => $other->value]) }}">{{ $other->title() }}</a> <code class="text-xs">{{ $other->value }}</code></li>
                @endforeach
            </ul>
        </details>
    </div>
</x-layouts::auth>
