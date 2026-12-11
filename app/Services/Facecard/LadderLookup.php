<?php

namespace App\Services\Facecard;

use App\Models\Competency;
use App\Models\CompetencyProficiencyLevel;
use Illuminate\Support\Collection;

/**
 * Resolving a spreadsheet's competency and level cells onto the masters, shared
 * by the Matrix Grade and Competency Assessment imports so both read a cell the
 * same way:
 *
 *  - a competency by its code, else its English name (both case-insensitive);
 *  - a level as `0` (level 0 — no rung), else the rung's number on that
 *    competency's ladder, its code, or its English name.
 *
 * Loads every competency with its ladder once, on first use.
 */
class LadderLookup
{
    /** @var Collection<string, Competency>|null */
    private ?Collection $byCode = null;

    /** @var Collection<string, Competency>|null */
    private ?Collection $byName = null;

    public function competency(string $value): ?Competency
    {
        $this->load();
        $key = mb_strtolower(trim($value));

        return $this->byCode->get($key) ?? $this->byName->get($key);
    }

    public static function isLevelZero(string $value): bool
    {
        return trim($value) === '0';
    }

    /**
     * A rung of this competency (never level 0 — test that first).
     */
    public function level(Competency $competency, string $value): ?CompetencyProficiencyLevel
    {
        $value = trim($value);
        $levels = $competency->proficiencyLevels;
        $needle = mb_strtolower($value);

        if (ctype_digit($value) && ($bySequence = $levels->firstWhere('sequence', (int) $value)) !== null) {
            return $bySequence;
        }

        return $levels->first(fn (CompetencyProficiencyLevel $l) => mb_strtolower((string) $l->code) === $needle)
            ?? $levels->first(fn (CompetencyProficiencyLevel $l) => mb_strtolower($l->name_en) === $needle);
    }

    private function load(): void
    {
        if ($this->byCode !== null) {
            return;
        }

        // withExists: MatrixGradeRules::targetErrors() asks each rung whether it has key behaviors.
        $all = Competency::with(['proficiencyLevels' => fn ($q) => $q->withExists('keyBehaviors')])->get();

        $this->byCode = $all->filter(fn (Competency $c) => (string) $c->code !== '')
            ->keyBy(fn (Competency $c) => mb_strtolower($c->code));
        $this->byName = $all->keyBy(fn (Competency $c) => mb_strtolower($c->name_en));
    }
}
