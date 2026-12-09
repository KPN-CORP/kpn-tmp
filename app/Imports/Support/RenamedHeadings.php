<?php

namespace App\Imports\Support;

use Illuminate\Support\Collection;

/**
 * Columns the templates have renamed, read under their current name.
 *
 * A column that holds a code is named after what it identifies -
 * `competency_code`, `competency_type_code`, `proficiency_level_code` - rather
 * than a bare `code` or the entity's name. Files downloaded before a rename
 * still carry the old heading, so each importer maps old => new before it reads
 * a row. The current name wins when a file somehow carries both.
 */
final class RenamedHeadings
{
    /**
     * @param  Collection<int, mixed>  $rows
     * @param  array<string, string>  $renamed  old heading => current heading
     * @return Collection<int, Collection<string, mixed>>
     */
    public static function apply(Collection $rows, array $renamed): Collection
    {
        return $rows->map(fn ($row) => collect(self::row(collect($row)->all(), $renamed)));
    }

    /**
     * @param  array<string, mixed>  $cells
     * @param  array<string, string>  $renamed
     * @return array<string, mixed>
     */
    public static function row(array $cells, array $renamed): array
    {
        foreach ($renamed as $old => $current) {
            if (! array_key_exists($old, $cells)) {
                continue;
            }

            if (! array_key_exists($current, $cells) || trim((string) $cells[$current]) === '') {
                $cells[$current] = $cells[$old];
            }

            unset($cells[$old]);
        }

        return $cells;
    }
}
