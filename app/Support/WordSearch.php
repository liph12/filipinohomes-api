<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Word-by-word search for the people lists (the public agents directory,
 * Agents & Teams, System Users). The typed text is split into words and EVERY
 * word has to turn up in SOME column, in any order — so "anthony leuterio",
 * "leuterio anthony" and "anthony orais" all find Anthony Gerard Orais
 * Leuterio, where a single LIKE on the whole phrase found nobody.
 *
 * A word is text, never a pattern: a typed % or _ is an ordinary character.
 * Column names come from code only, never from the request.
 */
final class WordSearch
{
    /** More words than this are ignored: a name never needs them and each one is another OR group. */
    public const MAX_WORDS = 6;

    /** @return list<string> */
    public static function words(?string $text): array
    {
        $words = preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice($words, 0, self::MAX_WORDS);
    }

    /** The LIKE pattern for one word, with LIKE's own characters escaped by "!". */
    public static function like(string $word): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';
    }

    /**
     * Narrow $query to rows where every word of $text is in one of $columns
     * (columns of the query's own table) or one of a relation's columns.
     * Blank text leaves the query alone.
     *
     * @param  list<string>  $columns  e.g. ['agents.first_name', 'agents.last_name']
     * @param  array<string, list<string>>  $relations  e.g. ['user' => ['users.email', 'users.name']]
     */
    public static function apply(Builder $query, ?string $text, array $columns, array $relations = []): void
    {
        foreach (self::words($text) as $word) {
            $like = self::like($word);

            $query->where(function (Builder $any) use ($like, $columns, $relations): void {
                foreach ($columns as $column) {
                    $any->orWhereRaw(self::clause($column), [$like]);
                }

                foreach ($relations as $relation => $relationColumns) {
                    $any->orWhereHas($relation, function (Builder $related) use ($like, $relationColumns): void {
                        $related->where(function (Builder $inRelated) use ($like, $relationColumns): void {
                            foreach ($relationColumns as $column) {
                                $inRelated->orWhereRaw(self::clause($column), [$like]);
                            }
                        });
                    });
                }
            });
        }
    }

    private static function clause(string $column): string
    {
        return "{$column} like ? escape '!'";
    }
}
