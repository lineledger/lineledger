<?php

namespace App\Support\Search;

use Illuminate\Database\Eloquent\Builder;

/**
 * A search box's text, split into words. Every word must match somewhere on
 * the record (AND across words, OR across fields), so "fortis 2026-10" finds
 * Fortis's October cheques. A word is matched as text, and also as an amount
 * or a date when it reads as one ({@see SearchToken}).
 *
 * Shared by global search and the list pages, so a "View all" link lands on a
 * list filtered the same way.
 */
final readonly class SearchTerms
{
    /** Words past this are ignored: each one adds a clause per field. */
    public const int MAX_TOKENS = 5;

    /**
     * @param  list<SearchToken>  $tokens
     */
    public function __construct(
        public string $raw,
        public array $tokens,
    ) {}

    public static function parse(?string $term): self
    {
        $raw = trim((string) $term);
        $words = $raw === '' ? [] : preg_split('/\s+/u', $raw, -1, PREG_SPLIT_NO_EMPTY);

        $tokens = array_map(
            static fn (string $word): SearchToken => SearchToken::parse($word),
            array_slice(array_values(array_unique($words ?: [])), 0, self::MAX_TOKENS),
        );

        return new self($raw, $tokens);
    }

    public function isEmpty(): bool
    {
        return $this->tokens === [];
    }

    /**
     * The cents the whole search names exactly ("4405.44" or "$4,405.44"), if
     * it is one amount with cents — the key for an exact-amount best match.
     */
    public function exactAmountCents(): ?int
    {
        if (count($this->tokens) !== 1 || ! $this->tokens[0]->exactAmount) {
            return null;
        }

        return $this->tokens[0]->amountRange[0] ?? null;
    }

    /**
     * Narrow $query to records matching every word. A blank search leaves the
     * query untouched.
     *
     * @template TBuilder of Builder<*>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function apply(Builder $query, SearchFields $fields): Builder
    {
        foreach ($this->tokens as $token) {
            $query->where(function (Builder $match) use ($token, $fields): void {
                $like = '%'.self::escapeLike($token->text).'%';

                if ($fields->numberScope === null) {
                    foreach ($fields->numbers as $column) {
                        $match->orWhere($match->qualifyColumn($column), 'like', $like);
                    }
                } elseif ($fields->numbers !== []) {
                    $match->orWhere(function (Builder $numbers) use ($fields, $like): void {
                        ($fields->numberScope)($numbers);

                        $numbers->where(function (Builder $any) use ($fields, $like): void {
                            foreach ($fields->numbers as $column) {
                                $any->orWhere($any->qualifyColumn($column), 'like', $like);
                            }
                        });
                    });
                }

                if (! $this->hasDetail($fields)) {
                    return;
                }

                $match->orWhere(function (Builder $detail) use ($token, $fields, $like): void {
                    if ($fields->detailScope !== null) {
                        ($fields->detailScope)($detail);
                    }

                    $detail->where(fn (Builder $any) => $this->matchDetail($any, $token, $fields, $like));
                });
            });
        }

        return $query;
    }

    /**
     * @param  Builder<*>  $query
     */
    private function matchDetail(Builder $query, SearchToken $token, SearchFields $fields, string $like): void
    {
        foreach ($fields->text as $column) {
            $query->orWhere($query->qualifyColumn($column), 'like', $like);
        }

        foreach ($fields->relations as $relation => $columns) {
            $query->orWhereHas($relation, function (Builder $related) use ($columns, $like): void {
                $related->where(function (Builder $any) use ($columns, $like): void {
                    foreach ($columns as $column) {
                        $any->orWhere($any->qualifyColumn($column), 'like', $like);
                    }
                });
            });
        }

        if ($token->amountRange !== null) {
            foreach ($fields->amounts as $column) {
                $this->orWhereAmount($query, $query->qualifyColumn($column), $token->amountRange);
            }

            foreach ($fields->relationAmounts as $relation => $columns) {
                $query->orWhereHas($relation, function (Builder $related) use ($columns, $token): void {
                    $related->where(function (Builder $any) use ($columns, $token): void {
                        foreach ($columns as $column) {
                            $this->orWhereAmount($any, $any->qualifyColumn($column), $token->amountRange);
                        }
                    });
                });
            }
        }

        if ($token->dateRange !== null && $fields->date !== null) {
            // Y-m-d strings on both sides: SQLite compares the literal text.
            $query->orWhereBetween($query->qualifyColumn($fields->date), $token->dateRange);
        }
    }

    /**
     * An amount matches whatever its sign: credits and refunds may be stored
     * negative, and nobody types the minus.
     *
     * @param  Builder<*>  $query
     * @param  array{0: int, 1: int}|null  $range
     */
    private function orWhereAmount(Builder $query, string $column, ?array $range): void
    {
        if ($range === null) {
            return;
        }

        [$low, $high] = $range;

        $query->orWhereBetween($column, [$low, $high])
            ->orWhereBetween($column, [-$high, -$low]);
    }

    private function hasDetail(SearchFields $fields): bool
    {
        return $fields->text !== [] || $fields->relations !== [] || $fields->amounts !== []
            || $fields->relationAmounts !== [] || $fields->date !== null;
    }

    /**
     * Escape LIKE wildcards so a typed % or _ matches itself.
     */
    public static function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }
}
