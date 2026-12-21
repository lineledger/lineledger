@props([
    /** @var list<string> why open documents in another currency aren't offered for payment */
    'notes' => [],
])

@if ($notes !== [])
    <flux:callout variant="warning" icon="exclamation-triangle" data-test="other-currency-notes">
        @foreach ($notes as $note)
            <flux:callout.text>{{ $note }}</flux:callout.text>
        @endforeach
    </flux:callout>
@endif
