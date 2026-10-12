<?php

namespace App\Services\Facecard;

/**
 * The verdict of a competency assessment, set per Matrix Grade as counts of
 * competencies met.
 *
 * A grade stores two cut-offs and the three bands follow from them, so they
 * can never leave a gap or overlap:
 *
 *   met <  need_development_min             Not Recommended
 *   need_development_min <= met < recommended_min   Need Development
 *   met >= recommended_min                  Recommended
 *
 * Valid when 1 <= need_development_min <= recommended_min <= competency count.
 * Equal cut-offs simply leave Need Development empty.
 *
 * Mirrored in resources/js/Components/Domain/verdictRange.ts.
 */
final class VerdictRange
{
    /**
     * The cut-offs that reproduce the original proportional rule — Recommended
     * at ≥ 7/9 met, Need Development at ≥ 5/9 — for this many competencies. What
     * a new grade starts from, and what existing rows were backfilled with.
     *
     * `met / total >= 7/9` is `met >= ceil(7·total / 9)`, done in integers so a
     * nine-competency grade gives exactly 7 and 5.
     *
     * @return array{recommended_min: int, need_development_min: int}
     */
    public static function suggest(int $total): array
    {
        if ($total <= 0) {
            return ['recommended_min' => 0, 'need_development_min' => 0];
        }

        return [
            'recommended_min' => max(1, intdiv(7 * $total + 8, 9)),
            'need_development_min' => max(1, intdiv(5 * $total + 8, 9)),
        ];
    }

    /**
     * Why these cut-offs don't fit a grade of `$total` competencies, keyed by
     * the field to blame; empty when they do.
     *
     * @return array<string, string>
     */
    public static function errors(?int $recommendedMin, ?int $needDevelopmentMin, int $total): array
    {
        $errors = [];

        if ($recommendedMin === null || $recommendedMin < 1) {
            $errors['recommended_min'] = 'Recommended must start at 1 or more competencies met.';
        } elseif ($recommendedMin > $total) {
            $errors['recommended_min'] = "Recommended can't need more than the {$total} competencies this grade has.";
        }

        if ($needDevelopmentMin === null || $needDevelopmentMin < 1) {
            $errors['need_development_min'] = 'Need Development must start at 1 or more competencies met.';
        } elseif ($recommendedMin !== null && $needDevelopmentMin > $recommendedMin) {
            $errors['need_development_min'] = 'Need Development must start at or below where Recommended starts.';
        }

        return $errors;
    }

    /**
     * `recommended` / `needDevelopment` / `notRecommended` — the locale keys the
     * profile uses — or null when there is nothing to judge. Cut-offs missing
     * (an assessment saved before they existed) fall back to the suggestion.
     */
    public static function verdict(int $met, int $total, ?int $recommendedMin, ?int $needDevelopmentMin): ?string
    {
        if ($total <= 0) {
            return null;
        }

        if ($recommendedMin === null || $needDevelopmentMin === null) {
            ['recommended_min' => $recommendedMin, 'need_development_min' => $needDevelopmentMin] = self::suggest($total);
        }

        return match (true) {
            $met >= $recommendedMin => 'recommended',
            $met >= $needDevelopmentMin => 'needDevelopment',
            default => 'notRecommended',
        };
    }
}
