<?php

namespace App\Services\Facecard;

use App\Models\Competency;
use App\Models\CompetencyProficiencyLevel;
use App\Models\MatrixGrade;
use App\Models\MatrixGradeCompetency;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads and writes the competency matrix per grade (Facecard Settings ->
 * Matrix Grade).
 */
class MatrixGradeSettingService
{
    /**
     * Every matrix cell with its targets, newest period first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function list(): Collection
    {
        return MatrixGrade::with('competencies')
            ->orderByDesc('period')
            ->orderBy('grade')
            ->orderBy('business_unit')
            ->orderBy('position')
            ->get()
            ->map(fn (MatrixGrade $m) => [
                'id' => $m->id,
                'period' => $m->period,
                'grade' => $m->grade,
                // null = every unit / every position.
                'business_unit' => $m->business_unit,
                'position' => $m->position,
                'recommended_min' => $m->recommended_min,
                'need_development_min' => $m->need_development_min,
                'competencies' => $m->competencies->map(fn (MatrixGradeCompetency $c) => [
                    'id' => $c->id,
                    'competency_id' => $c->competency_id,
                    // 0 = level 0, the same value the form posts back.
                    'target_proficiency_level_id' => $c->target_proficiency_level_id ?? 0,
                ])->values(),
                // ISO strings, so the list sorts on them; the page formats them.
                'created_at' => $m->created_at?->toIso8601String(),
                'updated_at' => $m->updated_at?->toIso8601String(),
            ]);
    }

    /**
     * The matrix as the competency-assessment form reads it for one employee:
     * per period + grade, the matrix that applies to their business unit and
     * position (the most specific one — {@see MatrixGrade::scopeApplicableTo()}),
     * with its targets, and the ladder of each competency they name (the form
     * scores the level reached on it).
     *
     * @return array{grades: list<array<string, mixed>>, competencies: list<array<string, mixed>>}
     */
    public function forAssessment(?string $businessUnit = null, ?string $position = null): array
    {
        $grades = MatrixGrade::with(['competencies.targetProficiencyLevel'])
            ->applicableTo($businessUnit, $position)
            ->get()
            // Most specific first, so the first per period + grade wins.
            ->unique(fn (MatrixGrade $m) => $m->period.'|'.mb_strtolower($m->grade))
            ->sortBy([['period', 'desc'], ['grade', 'asc']])
            ->values();

        $competencyIds = $grades->flatMap(fn (MatrixGrade $m) => $m->competencies->pluck('competency_id'))->unique();

        $competencies = Competency::with(['competencyType', 'proficiencyLevels.keyBehaviors'])
            ->whereIn('id', $competencyIds)->orderBy('name_en')->get();

        return [
            'grades' => $grades->map(fn (MatrixGrade $m) => [
                'period' => $m->period,
                'grade' => $m->grade,
                // Which matrix applied — null = every unit / every position.
                'business_unit' => $m->business_unit,
                'position' => $m->position,
                'recommended_min' => $m->recommended_min,
                'need_development_min' => $m->need_development_min,
                'targets' => $m->competencies->map(fn (MatrixGradeCompetency $t) => [
                    'competency_id' => $t->competency_id,
                    'target_sequence' => $t->targetProficiencyLevel?->sequence ?? 0,
                    'target_level_id' => $t->target_proficiency_level_id ?? 0,
                ])->values()->all(),
            ])->values()->all(),
            'competencies' => $competencies->map(fn (Competency $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'name_en' => $c->name_en,
                'name_id' => $c->name_id,
                'competency_type' => $c->competencyType?->name_en,
                'levels' => $c->proficiencyLevels->map(fn (CompetencyProficiencyLevel $l) => [
                    'id' => $l->id,
                    'sequence' => $l->sequence,
                    'code' => $l->code,
                    'name_en' => $l->name_en,
                    'name_id' => $l->name_id,
                    'is_active' => (bool) $l->is_active,
                    // What the assessor picks from when an Area of Development
                    // is planned "with key behavior" (the target level's).
                    'key_behaviors' => $l->keyBehaviors->map(fn ($b) => [
                        'id' => $b->id,
                        'name_en' => $b->name_en,
                        'name_id' => $b->name_id,
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * Create or update one cell and replace its targets.
     *
     * Targets are matched by competency (unique within a cell), so a
     * competency that stays keeps its row id and only has its level updated;
     * new competencies are added and the ones the form dropped are deleted.
     *
     * The verdict cut-offs are taken from `$data` when given (the form always
     * sends them). Otherwise — a seeder, or an import row that leaves them
     * blank — the grade keeps what it stores, and falls back to the
     * suggestion when that no longer fits its competency count.
     *
     * @param  array{period: int|string, grade: string, business_unit?: string|null, position?: string|null, recommended_min?: int|null, need_development_min?: int|null, competencies: list<array{competency_id: int|string, target_proficiency_level_id: int|string}>}  $data
     */
    public function save(?MatrixGrade $matrixGrade, array $data): MatrixGrade
    {
        return DB::transaction(function () use ($matrixGrade, $data) {
            $matrixGrade ??= new MatrixGrade;
            $matrixGrade->fill([
                'period' => (int) $data['period'],
                'grade' => $data['grade'],
                'business_unit' => $data['business_unit'] ?? null,
                'position' => $data['position'] ?? null,
            ]);
            // The cut-offs are settled once the targets are in (they depend on
            // how many there are); a new row needs a placeholder until then.
            $matrixGrade->recommended_min ??= 0;
            $matrixGrade->need_development_min ??= 0;
            $matrixGrade->save();

            $existing = $matrixGrade->competencies()->get()->keyBy('competency_id');
            $kept = [];

            foreach ($data['competencies'] as $row) {
                $competencyId = (int) $row['competency_id'];
                // 0 is level 0, which points at no rung.
                $levelId = (int) $row['target_proficiency_level_id'] ?: null;
                $kept[] = $competencyId;

                if ($target = $existing->get($competencyId)) {
                    $target->update(['target_proficiency_level_id' => $levelId]);
                } else {
                    $matrixGrade->competencies()->create([
                        'competency_id' => $competencyId,
                        'target_proficiency_level_id' => $levelId,
                    ]);
                }
            }

            $matrixGrade->competencies()->whereNotIn('competency_id', $kept)->delete();

            $total = count($kept);
            $recommended = $data['recommended_min'] ?? $matrixGrade->recommended_min;
            $needDevelopment = $data['need_development_min'] ?? $matrixGrade->need_development_min;
            $ranges = VerdictRange::errors($recommended, $needDevelopment, $total) === []
                ? ['recommended_min' => (int) $recommended, 'need_development_min' => (int) $needDevelopment]
                : VerdictRange::suggest($total);

            // Saved with a fresh updated_at even when the cut-offs did not
            // change, so a change to the targets alone still reads as an edit.
            $matrixGrade->forceFill($ranges)->touch();

            return $matrixGrade;
        });
    }
}
