<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * What the search box shows: the best matches lifted to the top, then each
 * group (without those rows), and a "View all" link for each group that has
 * more rows than it shows.
 */
final readonly class GlobalSearchResults
{
    /**
     * @param  Collection<int, GlobalSearchResult>  $bestMatches
     * @param  array<string, Collection<int, GlobalSearchResult>>  $groups
     * @param  array<string, string>  $viewAll  group => list page filtered by the search
     */
    public function __construct(
        public Collection $bestMatches,
        public array $groups,
        public array $viewAll,
    ) {}

    public function isEmpty(): bool
    {
        return $this->bestMatches->isEmpty()
            && collect($this->groups)->every(fn (Collection $rows): bool => $rows->isEmpty());
    }

    public static function empty(): self
    {
        return new self(collect(), [], []);
    }
}
