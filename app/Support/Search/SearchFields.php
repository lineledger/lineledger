<?php

namespace App\Support\Search;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a search looks at on one kind of record ({@see SearchTerms::apply()}).
 *
 * Numbers are always searched. Everything else is the record's "detail" —
 * which a $detailScope can narrow (e.g. to journal entries a viewer may read
 * the memo of), leaving the number searchable either way.
 */
final readonly class SearchFields
{
    /**
     * @param  list<string>  $numbers  document number columns (also the "best match" key)
     * @param  list<string>  $text  other text columns on the record
     * @param  array<string, list<string>>  $relations  relation => its text columns
     * @param  list<string>  $amounts  cents columns on the record
     * @param  array<string, list<string>>  $relationAmounts  relation => its cents columns
     * @param  string|null  $date  the record's date column
     * @param  (Closure(Builder<*>): mixed)|null  $detailScope  narrows which records' detail is searched
     */
    public function __construct(
        public array $numbers = [],
        public array $text = [],
        public array $relations = [],
        public array $amounts = [],
        public array $relationAmounts = [],
        public ?string $date = null,
        public ?Closure $detailScope = null,
    ) {}

    /**
     * The same fields, with the detail narrowed by $scope.
     *
     * @param  Closure(Builder<*>): mixed  $scope
     */
    public function withDetailScope(Closure $scope): self
    {
        return new self(
            numbers: $this->numbers,
            text: $this->text,
            relations: $this->relations,
            amounts: $this->amounts,
            relationAmounts: $this->relationAmounts,
            date: $this->date,
            detailScope: $scope,
        );
    }
}
