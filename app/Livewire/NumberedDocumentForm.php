<?php

namespace App\Livewire;

use App\Models\Company;
use App\Services\Posting\SuggestedNumbers;
use App\Support\Database\OrganizationTurn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A form for a document with a number. A new document's page suggests the
 * next number as it opens ({@see self::suggestNumber()}), and two people with
 * the page open are shown the same one. Left as it is, it is only a preview:
 * the document is saved under it if it is still free by then, and under the
 * next number if somebody else has used it. A number the person typed is theirs
 * to choose, so it is refused when it is taken, and never changed.
 *
 *     protected function numberedDocument(): array
 *     {
 *         return ['invoice_no', Invoice::class, $this->invoice];
 *     }
 *
 * The form takes its rules from numberRules() and gives its Action
 * numberToSave(), which is null for "the number is yours to pick".
 *
 * A base class rather than a trait in Concerns, so that PHPStan reads it: a
 * trait only the Volt pages use is never analysed.
 *
 * @property Company $company
 */
abstract class NumberedDocumentForm extends Component
{
    /** What the page suggested when it opened. */
    #[Locked]
    public string $suggestedNumber = '';

    /**
     * The property the number is typed into, the kind of document, its record
     * once there is one, and the column when it isn't named like the property.
     *
     * @return array{0: string, 1: class-string<Model>, 2: Model|null, 3?: string}
     */
    abstract protected function numberedDocument(): array;

    protected function suggestNumber(string $number): void
    {
        [$property] = $this->numberedDocument();

        $this->{$property} = $this->suggestedNumber = $number;
    }

    /**
     * @return list<mixed>
     */
    protected function numberRules(): array
    {
        return ['required', 'string', 'max:40', ...($this->numberIsSuggested() ? [] : [$this->numberIsFree()])];
    }

    /**
     * @return array<string, string> messages for the number's rules, when the usual ones won't do
     */
    protected function numberMessages(): array
    {
        return [];
    }

    /**
     * The number for the Action: what the person typed, or null when they left
     * the suggestion. Call it as the document is saved: it has the rest checked
     * once the save has its turn, when nobody else can take a number anymore.
     */
    protected function numberToSave(): ?string
    {
        [$property, $modelClass] = $this->numberedDocument();

        if (! $this->numberIsSuggested()) {
            OrganizationTurn::check(fn () => $this->ensureNumberIsFree());

            return $this->{$property};
        }

        OrganizationTurn::check(function () use ($modelClass): void {
            // This page has saved a document already: a double click, or the
            // request sent twice. The number is what tells that apart from two
            // documents, so then it has to be free, as a typed one does.
            $saved = "document-form:{$this->getId()}:{$this->suggestedNumber}";

            if (Cache::add($saved, true, now()->addDay())) {
                DB::afterRollBack(fn () => Cache::forget($saved));
            } else {
                $this->ensureNumberIsFree();
            }

            app(SuggestedNumbers::class)->prefer($modelClass, $this->suggestedNumber);
        });

        return null;
    }

    /** A new document that still shows the number its page suggested. */
    protected function numberIsSuggested(): bool
    {
        [$property, , $record] = $this->numberedDocument();

        return ! $record?->exists && $this->suggestedNumber !== '' && trim($this->{$property}) === $this->suggestedNumber;
    }

    /**
     * A page that stays open once its document is saved (posting it failed)
     * shows the number it was saved under.
     */
    public function dehydrate(): void
    {
        [$property, , $record, $column] = [...$this->numberedDocument(), null];

        if ($record?->wasRecentlyCreated && $this->{$property} === $this->suggestedNumber) {
            $this->{$property} = (string) $record->getAttribute($column ?? $property);
        }
    }

    private function ensureNumberIsFree(): void
    {
        [$property] = $this->numberedDocument();

        Validator::make([$property => $this->{$property}], [$property => [$this->numberIsFree()]], $this->numberMessages())->validate();
    }

    private function numberIsFree(): Unique
    {
        [$property, $modelClass, $record, $column] = [...$this->numberedDocument(), null];

        return Rule::unique((new $modelClass)->getTable(), $column ?? $property)
            ->where('company_id', $this->company->id)
            ->ignore($record?->getKey());
    }
}
