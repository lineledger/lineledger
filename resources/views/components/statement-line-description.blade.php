@props([
    'line',
    'editable' => false,
])

{{--
    A bank line's description on the import wizard and the For Review feed: the
    one that will be posted, with the bank's own under it once they differ. The
    pencil opens it for editing; leaving the field saves it through the host's
    saveLineMemo() (ManagesStatementLineDetails).

    Props:
      line      the BankStatementLine
      editable  whether the viewer may change it, and the line can still be posted
--}}
@php
    $text = (string) $line->bookDescription();
    $bank = trim((string) $line->description);
@endphp

@if (! $editable)
    <div {{ $attributes }}>
        {{ $text }}
        @if ($line->memo)
            <div class="text-xs text-muted-foreground">{{ __('Bank: :description', ['description' => $bank]) }}</div>
        @endif
    </div>
@else
    <div
        {{ $attributes }}
        wire:key="memo-{{ $line->id }}-{{ md5($text) }}"
        x-data="{
            editing: false,
            text: @js($text),
            edit() {
                this.editing = true;
                this.$nextTick(() => this.$root.querySelector('input').focus());
            },
            save() {
                this.editing = false;
                if (this.text.trim() !== @js($text)) this.$wire.saveLineMemo({{ $line->id }}, this.text);
            },
            cancel() {
                this.text = @js($text);
                this.editing = false;
            },
        }"
    >
        <div class="flex items-start gap-1" x-show="! editing">
            <span data-test="line-description-{{ $line->id }}">{{ $text }}</span>
            <flux:button size="xs" variant="ghost" icon="pencil" x-on:click="edit()" :aria-label="__('Change the description')" data-test="line-description-edit-{{ $line->id }}" />
        </div>
        <div x-show="editing" x-cloak>
            <flux:input
                size="sm"
                class="min-w-[14rem]"
                x-model="text"
                x-on:blur="if (editing) save()"
                x-on:keydown.enter.prevent="$el.blur()"
                x-on:keydown.escape.prevent.stop="cancel()"
                maxlength="255"
                :placeholder="$bank"
                :aria-label="__('Description')"
                data-test="line-description-input-{{ $line->id }}"
            />
        </div>
        @if ($line->memo)
            <div class="text-xs text-muted-foreground">{{ __('Bank: :description', ['description' => $bank]) }}</div>
        @endif
    </div>
@endif
