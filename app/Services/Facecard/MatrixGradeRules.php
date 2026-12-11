<?php

namespace App\Services\Facecard;

use App\Http\Requests\SaveMatrixGradeRequest;
use App\Imports\MatrixGradeImport;
use App\Models\Competency;
use App\Models\CompetencyProficiencyLevel;
use App\Models\MatrixGrade;
use App\Services\CorporateScopeService;

/**
 * The cross-master rules for a matrix-grade target, shared by the Matrix Grade
 * drawer ({@see SaveMatrixGradeRequest}) and the Import
 * Center ({@see MatrixGradeImport}), so the two can never accept
 * different things.
 *
 *  - the business unit / position (both optional, blank = "all") must exist
 *    in the corporate data, exempting what the cell already stores;
 *  - the grade must be a corporate grade, exempting the one the cell already
 *    stores, and skipped when kpncorp can't be read;
 *  - the target is level 0 (no rung) or a rung of the chosen competency — no
 *    exemption there, since a rung's owner never changes;
 *  - a rung target must have key behaviors — no exemption either: an
 *    assessment falling short of it plans one IDP plan per key behavior, so a
 *    rung with none would leave that assessment unsaveable;
 *  - an inactive competency or rung can't be newly picked, but what the cell
 *    already stores is exempt, so switching a master off never makes an
 *    unrelated edit impossible.
 */
class MatrixGradeRules
{
    public function __construct(private readonly CorporateScopeService $corporate) {}

    public function gradeError(string $grade, ?MatrixGrade $current): ?string
    {
        $grades = $this->corporate->grades();

        if ($grades === [] || in_array($grade, $grades, true) || $grade === $current?->grade) {
            return null;
        }

        return "'{$grade}' is not a corporate grade.";
    }

    /**
     * Problems with the cell's business unit / position (null = "all"), keyed
     * by field. The unit must be in the corporate master; the position must be
     * one held in the corporate data — inside the chosen unit when there is
     * one. What the cell already stores is exempt, and each check is skipped
     * when kpncorp can't be read.
     *
     * @return array<string, string>
     */
    public function scopeErrors(?string $businessUnit, ?string $position, ?MatrixGrade $current): array
    {
        $errors = [];

        $units = $this->corporate->businessUnits();
        if ($businessUnit !== null && $units !== [] && $businessUnit !== $current?->business_unit
            && ! in_array(mb_strtolower($businessUnit), array_map('mb_strtolower', $units), true)) {
            $errors['business_unit'] = "'{$businessUnit}' is not a corporate business unit.";
        }

        $samePosition = $position === $current?->position && $businessUnit === $current?->business_unit;
        if ($position !== null && ! $samePosition && ! isset($errors['business_unit'])) {
            $byUnit = $this->corporate->positionsByBusinessUnit();
            $known = $businessUnit === null
                ? $this->corporate->positions()
                : $this->positionsOf($byUnit, $businessUnit);

            if ($byUnit !== [] && ! in_array(mb_strtolower($position), array_map('mb_strtolower', $known), true)) {
                $errors['position'] = $businessUnit === null
                    ? "'{$position}' is not a corporate position."
                    : "'{$position}' is not a position in {$businessUnit}.";
            }
        }

        return $errors;
    }

    /**
     * The canonical spelling of a business unit / position typed by hand
     * (an import cell), or the value itself when it names none.
     */
    public function canonicalBusinessUnit(?string $value): ?string
    {
        return $value === null ? null : $this->canonical($value, $this->corporate->businessUnits());
    }

    public function canonicalPosition(?string $value): ?string
    {
        return $value === null ? null : $this->canonical($value, $this->corporate->positions());
    }

    /**
     * @param  array<string, list<string>>  $byUnit
     * @return list<string>
     */
    private function positionsOf(array $byUnit, string $businessUnit): array
    {
        foreach ($byUnit as $unit => $positions) {
            if (mb_strtolower($unit) === mb_strtolower($businessUnit)) {
                return $positions;
            }
        }

        return [];
    }

    /** @param  list<string>  $options */
    private function canonical(string $value, array $options): string
    {
        foreach ($options as $option) {
            if (mb_strtolower($option) === mb_strtolower($value)) {
                return $option;
            }
        }

        return $value;
    }

    /**
     * Problems with one target, keyed by the field they belong to
     * (`competency_id` / `target_proficiency_level_id`).
     *
     * @param  list<int>  $storedCompetencyIds  what the cell already stores
     * @param  list<int|null>  $storedLevelIds
     * @return array<string, string>
     */
    public function targetErrors(
        Competency $competency,
        ?CompetencyProficiencyLevel $level,
        array $storedCompetencyIds,
        array $storedLevelIds,
    ): array {
        $errors = [];

        if (! $competency->is_active && ! in_array($competency->id, $storedCompetencyIds, true)) {
            $errors['competency_id'] = "'{$competency->name_en}' is inactive.";
        }

        // Level 0 points at no rung, so there is nothing more to check.
        if ($level === null) {
            return $errors;
        }

        if ($level->competency_id !== $competency->id) {
            $errors['target_proficiency_level_id'] = "'{$level->name_en}' is not a proficiency level of '{$competency->name_en}'.";
        } elseif (! ($level->key_behaviors_exists ?? $level->keyBehaviors()->exists())) {
            $errors['target_proficiency_level_id'] = "'{$level->name_en}' of '{$competency->name_en}' has no key behaviors, so an employee below it could not be given a development plan. Add its key behaviors in Master Competency first.";
        } elseif (! $level->is_active && ! in_array($level->id, $storedLevelIds, true)) {
            $errors['target_proficiency_level_id'] = "'{$level->name_en}' is inactive.";
        }

        return $errors;
    }
}
