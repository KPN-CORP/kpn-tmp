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
 *  - the grade must be a corporate grade, exempting the one the cell already
 *    stores, and skipped when kpncorp can't be read;
 *  - the target is level 0 (no rung) or a rung of the chosen competency — no
 *    exemption there, since a rung's owner never changes;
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
        } elseif (! $level->is_active && ! in_array($level->id, $storedLevelIds, true)) {
            $errors['target_proficiency_level_id'] = "'{$level->name_en}' is inactive.";
        }

        return $errors;
    }
}
