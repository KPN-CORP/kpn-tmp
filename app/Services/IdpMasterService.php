<?php

namespace App\Services;

use App\Enums\MasterDataType;
use App\Models\Competency;
use App\Models\CompetencyImplementation;
use App\Models\CompetencyProficiencyLevel;
use App\Models\CompetencyType;
use App\Models\DevelopmentProgram;
use App\Models\IndividualDevelopmentPlan;
use App\Models\Training;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Writes for the IDP master data behind the shared `/idp-setting/masters`
 * endpoints. One method per operation, dispatching on {@see MasterDataType}.
 *
 * The `$data` arrays it takes are the validated request payloads, still in the
 * wire shape the settings screens post (`value_en` / `value_id` / `*_ids`).
 * Translating that to the stored column names happens here, in one place.
 */
class IdpMasterService
{
    public function __construct(private readonly MasterStatusAudit $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(MasterDataType $type, array $data): Model
    {
        return DB::transaction(function () use ($type, $data) {
            /** @var Model $master */
            $master = $type->modelClass()::create($this->attributes($type, $data));

            $this->syncLinks($type, $master, $data);

            // A master created switched off is a transition worth recording;
            // one created active is just the default and needs no entry.
            if ($type->hasActiveState() && ! $master->is_active) {
                $this->audit->record($type->value, $master->id, $master->name_en, false, Auth::user());
            }

            return $master;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $presentKeys  request keys the form actually sent,
     *                                           so an edit never wipes links it did not manage
     */
    public function update(MasterDataType $type, Model $master, array $data, array $presentKeys = []): Model
    {
        return DB::transaction(function () use ($type, $master, $data, $presentKeys) {
            $previousName = $master->name_en;
            $wasActive = (bool) $master->is_active;

            $master->fill($this->attributes($type, $data))->save();

            $linksChanged = $this->syncLinks($type, $master, $data, $presentKeys);

            /*
             * A master's lists — its business units, its rungs, its
             * sub-competencies, the programs it links to — live in other
             * tables, so an edit that only re-points them changes no column
             * here: Eloquent writes nothing and `updated_at` would stand still
             * while the master had plainly been edited. Touching it only when
             * a link ACTUALLY changed keeps the other half of the rule, which
             * the audit trail below depends on too: re-saving an unchanged
             * form records nothing.
             */
            if ($linksChanged && ! $master->wasChanged()) {
                $master->touch();
            }

            $this->cascadeRename($type, $previousName, $master->name_en);

            // Only the transition is logged, so re-saving an unchanged form
            // never adds an entry.
            if ($type->hasActiveState() && $wasActive !== (bool) $master->is_active) {
                $this->audit->record(
                    $type->value,
                    $master->id,
                    $master->name_en,
                    (bool) $master->is_active,
                    Auth::user(),
                );
            }

            return $master;
        });
    }

    /**
     * Flip a master's active flag from the list screen, recording who did it.
     * A no-op when the flag is already in the requested state, so a double
     * click never writes a second audit entry.
     */
    public function setActive(MasterDataType $type, Model $master, bool $active): void
    {
        if ((bool) $master->is_active === $active) {
            return;
        }

        $master->forceFill(['is_active' => $active])->save();

        $this->audit->record($type->value, $master->id, $master->name_en, $active, Auth::user());
    }

    /**
     * This master's activate / deactivate history, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function statusHistory(MasterDataType $type, int $id): array
    {
        return $this->audit->for($type->value, $id);
    }

    /**
     * Why this row cannot be deleted, or null when it can.
     */
    public function deletionBlocker(MasterDataType $type, Model $master): ?string
    {
        $name = $master->name_en;

        $blocked = match ($type) {
            MasterDataType::CompetencyType => $this->firstBlocker([
                [Competency::where('competency_type_id', $master->id), 'it is assigned to a competency'],
                [DevelopmentProgram::where('competency_type_id', $master->id), 'it is assigned to a development program'],
                [CompetencyImplementation::where('competency_type_id', $master->id), 'it is used in a master implementation'],
                [$master->trainings(), 'it is assigned to a master training'],
            ]),

            // A competency owns the proficiency levels other screens select,
            // so deleting one would take those rungs (and everything pointing
            // at them) with it.
            MasterDataType::CompetencyName => $this->firstBlocker([
                [$master->implementations(), 'it is used in a master implementation'],
                [$master->trainings(), 'it is assigned to a master training'],
                [$master->developmentPrograms(), 'it is developed by a development program'],
                [$master->matrixGradeTargets(), 'it is used in the matrix grade'],
                [$master->assessmentScores(), 'it is used in a competency assessment'],
            ]),

            MasterDataType::Training => $this->firstBlocker([
                [$master->developmentPrograms(), 'it names a development program'],
            ]),

            MasterDataType::DevelopmentProgram, MasterDataType::ReviewTools => null,
        };

        if ($blocked !== null) {
            return "Cannot delete '{$name}': {$blocked}.";
        }

        // Anything an IDP row names verbatim stays undeletable while in use.
        $column = $type->idpColumn();
        if ($column !== null && IndividualDevelopmentPlan::where($column, $name)->exists()) {
            return "Cannot delete '{$name}': it is used in an IDP.";
        }

        return null;
    }

    public function delete(MasterDataType $type, Model $master): void
    {
        // Link rows cascade in the database; only the row itself is removed here.
        $master->delete();
    }

    /**
     * The stored column values for a master row, per kind.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(MasterDataType $type, array $data): array
    {
        $attributes = [
            'name_en' => $data['value_en'],
            'name_id' => $this->nullIfBlank($data['value_id'] ?? null),
        ];

        if ($type->hasDescription()) {
            $attributes['description_en'] = $data['description_en'] ?? null;
            $attributes['description_id'] = $data['description_id'] ?? null;
        }

        if ($type->hasActiveState()) {
            // Absent means active: a form that never shows the switch (and any
            // older caller) keeps creating usable masters.
            $attributes['is_active'] = (bool) ($data['is_active'] ?? true);
        }

        return $attributes + match ($type) {
            // A type's short identifier. Trimmed rather than stored verbatim:
            // it is unique, and trailing whitespace would make two codes that
            // read alike collide on neither the index nor the eye.
            MasterDataType::CompetencyType => [
                'code' => $this->code($data),
            ],

            MasterDataType::CompetencyName => [
                'code' => $this->code($data),
                'competency_type_id' => $data['competency_type_id'] ?? null,
            ],

            MasterDataType::DevelopmentProgram => $this->programAttributes($data),

            MasterDataType::Training => $this->trainingAttributes($data),

            default => [],
        };
    }

    /**
     * What a master training is scoped to: the year it is filed under, and the
     * competency it builds, through its type. Everything else it carries is a
     * list — the proficiency levels it targets, and the business units / work
     * locations it is offered in — and those are synced in {@see syncLinks()}.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function trainingAttributes(array $data): array
    {
        return [
            'period' => isset($data['period']) ? (int) $data['period'] : null,
            'competency_type_id' => $data['competency_type_id'] ?? null,
            'competency_id' => $data['competency_id'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function programAttributes(array $data): array
    {
        $typeId = $data['competency_type_id'] ?? null;
        $isOthers = $this->isOthersType($typeId);

        return [
            'development_model_id' => $data['development_model_id'] ?? null,
            'competency_type_id' => $typeId,
            // Where the name came from: a training, or null when it was typed.
            // The name itself is already in `value_en` / `value_id`, copied off
            // the training during validation.
            'training_id' => $data['training_id'] ?? null,
            // An "Others" program free-types its proficiency level rather than
            // taking it from an implementation, so the two are mutually
            // exclusive. Its competency is a real master either way.
            'proficiency_level_id' => $isOthers ? null : ($data['proficiency_level_id'] ?? null),
            'custom_proficiency_level' => $isOthers ? ($data['custom_proficiency_level'] ?? null) : null,
        ];
    }

    /**
     * Bring the many-to-many links in step with the submitted selection.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $presentKeys
     */
    private function syncLinks(MasterDataType $type, Model $master, array $data, array $presentKeys = []): bool
    {
        $changed = false;

        if ($type === MasterDataType::CompetencyName) {
            /** @var Competency $master */

            // Program links are also editable from the program side, so only
            // touch them when this form actually sent them.
            if ($presentKeys === [] || in_array('related_programs', $presentKeys, true)) {
                $changed = $this->pivotChanged(
                    $master->developmentPrograms()->sync($this->intList($data['related_programs'] ?? []))
                ) || $changed;
            }

            // Sub-competencies belong to this form alone, but the same guard
            // applies: a caller that did not send them must not wipe them.
            if ($presentKeys === [] || in_array('sub_competencies', $presentKeys, true)) {
                $changed = $this->syncSubCompetencies($master, $data['sub_competencies'] ?? []) || $changed;
            }

            if ($presentKeys === [] || in_array('proficiency_levels', $presentKeys, true)) {
                $changed = $this->syncOwnedProficiencyLevels($master, $data['proficiency_levels'] ?? [])
                    || $changed;
            }

            return $changed;
        }

        if ($type === MasterDataType::CompetencyType) {
            /** @var CompetencyType $master */
            return $this->replaceValues(
                $master->businessUnits(),
                'business_unit',
                $data['business_units'] ?? [],
            );
        }

        if ($type === MasterDataType::Training) {
            /** @var Training $master */
            // Each call is made BEFORE the ORs: `||` short-circuits, which
            // would skip the writes that follow the first change.
            $levels = $this->pivotChanged(
                $master->proficiencyLevels()->sync($this->intList($data['proficiency_level_ids'] ?? []))
            );

            // The corporate scope is raw strings, so each list is replaced
            // wholesale — the same way a program's grades are.
            $units = $this->replaceValues(
                $master->businessUnits(),
                'business_unit',
                $data['business_units'] ?? [],
            );
            $sites = $this->replaceValues(
                $master->workLocations(),
                'work_location',
                $data['work_locations'] ?? [],
            );

            return $levels || $units || $sites;
        }

        if ($type === MasterDataType::DevelopmentProgram) {
            /** @var DevelopmentProgram $master */
            $competencies = $this->pivotChanged(
                $master->competencies()->sync($this->intList($data['related_competencies'] ?? []))
            );

            $grades = $this->replaceValues($master->grades(), 'grade', $data['grades'] ?? []);

            return $competencies || $grades;
        }

        return $changed;
    }

    /**
     * Whether a `sync()` on a pivot actually moved anything.
     *
     * @param  array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}  $result
     */
    private function pivotChanged(array $result): bool
    {
        return $result['attached'] !== []
            || $result['detached'] !== []
            || $result['updated'] !== [];
    }

    /**
     * Bring a competency's own proficiency ladder in step with the submitted
     * rows, and each rung's key behaviors with it.
     *
     * Same id-preserving contract as {@see syncSubCompetencies()}: a row that
     * comes back with its own id is updated in place (so renumbering or
     * renaming a rung keeps its identity, and its activation history keeps
     * pointing at the same row), rows with no id — or an id belonging to
     * another competency — are created, and rows the form no longer carries are
     * deleted, taking their behaviors with them. A rung with a blank name is
     * dropped rather than saved.
     *
     * The rung's `sequence` is NOT taken from the request: the ladder is ordered
     * by row position on the form (moved with up/down buttons), so the position
     * in the submitted list is the order. It is counted over the rows actually
     * kept, since the submitted keys are deliberately not re-indexed after the
     * blank ones are dropped — using the array key would leave gaps.
     *
     * Switching a rung on or off is recorded in the same audit log the masters
     * use, so the per-row history reads back the way theirs does.
     */
    private function syncOwnedProficiencyLevels(Competency $competency, mixed $rows): bool
    {
        $existing = $competency->proficiencyLevels()->get()->keyBy('id');
        $keep = [];
        $sequence = 0;
        $changed = false;

        foreach ((array) $rows as $row) {
            $row = (array) $row;

            $name = trim((string) ($row['name_en'] ?? ''));

            if ($name === '') {
                continue;
            }

            $attributes = [
                // Trimmed for the same reason the masters' codes are: the code
                // is unique within the competency, and trailing whitespace
                // would make two codes that read alike collide on neither the
                // index nor the eye.
                'code' => $this->code($row),
                'name_en' => $name,
                'name_id' => $this->nullIfBlank($row['name_id'] ?? null),
                'description_en' => $this->nullIfBlank($row['description_en'] ?? null),
                'description_id' => $this->nullIfBlank($row['description_id'] ?? null),
                'sequence' => ++$sequence,
                'is_active' => (bool) ($row['is_active'] ?? true),
            ];

            $level = $existing->get((int) ($row['id'] ?? 0));

            if ($level !== null) {
                $wasActive = (bool) $level->is_active;
                $level->update($attributes);
                $changed = $level->wasChanged() || $changed;

                // Only the transition is logged, so re-saving an unchanged
                // ladder adds nothing.
                if ($wasActive !== (bool) $level->is_active) {
                    $this->audit->record(
                        MasterStatusAudit::COMPETENCY_LEVEL,
                        $level->id,
                        $level->name_en,
                        (bool) $level->is_active,
                        Auth::user(),
                    );
                }
            } else {
                $level = $competency->proficiencyLevels()->create($attributes);
                $changed = true;

                // A rung created switched off is a transition worth recording;
                // one created active is just the default.
                if (! $level->is_active) {
                    $this->audit->record(
                        MasterStatusAudit::COMPETENCY_LEVEL,
                        $level->id,
                        $level->name_en,
                        false,
                        Auth::user(),
                    );
                }
            }

            $keep[] = $level->id;

            // A behavior changing under an unchanged rung still means the form
            // was edited, so it counts.
            $changed = $this->syncOwnedKeyBehaviors($level, $row['key_behaviors'] ?? []) || $changed;
        }

        $removed = $competency->proficiencyLevels()
            ->when($keep !== [], fn ($q) => $q->whereNotIn('id', $keep))
            ->delete();

        return $changed || $removed > 0;
    }

    /**
     * The key behaviors of one rung, same id-preserving contract as the rungs
     * themselves — and, like them, ordered by their position in the submitted
     * list rather than by a number the form sends.
     */
    private function syncOwnedKeyBehaviors(CompetencyProficiencyLevel $level, mixed $rows): bool
    {
        $existing = $level->keyBehaviors()->get()->keyBy('id');
        $keep = [];
        $sequence = 0;
        $changed = false;

        foreach ((array) $rows as $row) {
            $row = (array) $row;

            $attributes = [
                'name_en' => trim((string) ($row['name_en'] ?? '')),
                'name_id' => $this->nullIfBlank($row['name_id'] ?? null),
                'sequence' => $sequence + 1,
            ];

            if ($attributes['name_en'] === '') {
                continue;
            }

            $sequence++;

            $behavior = $existing->get((int) ($row['id'] ?? 0));

            if ($behavior !== null) {
                $behavior->update($attributes);
                $changed = $behavior->wasChanged() || $changed;
                $keep[] = $behavior->id;

                continue;
            }

            $keep[] = $level->keyBehaviors()->create($attributes)->id;
            $changed = true;
        }

        $removed = $level->keyBehaviors()
            ->when($keep !== [], fn ($q) => $q->whereNotIn('id', $keep))
            ->delete();

        return $changed || $removed > 0;
    }

    /**
     * Bring a competency's sub-competencies in step with the submitted rows.
     *
     * Unlike the other child lists here this is not a wholesale replace: a row
     * that came back with its own id is UPDATED in place, so ids stay stable
     * across an edit (renaming one part of a competency does not silently
     * replace it with a new row). Rows with no id — or an id belonging to
     * another competency — are created; rows the form no longer carries are
     * deleted. A row with a blank name is dropped: the form's own remove button
     * is how a row goes away, but an unfilled one should not become a record.
     */
    private function syncSubCompetencies(Competency $competency, mixed $rows): bool
    {
        $existing = $competency->subCompetencies()->get()->keyBy('id');
        $keep = [];
        $changed = false;

        foreach ((array) $rows as $row) {
            $row = (array) $row;

            $attributes = [
                'name_en' => trim((string) ($row['name_en'] ?? '')),
                'name_id' => $this->nullIfBlank($row['name_id'] ?? null),
                'description_en' => $this->nullIfBlank($row['description_en'] ?? null),
                'description_id' => $this->nullIfBlank($row['description_id'] ?? null),
            ];

            if ($attributes['name_en'] === '') {
                continue;
            }

            $current = $existing->get((int) ($row['id'] ?? 0));

            if ($current !== null) {
                $current->update($attributes);
                $changed = $current->wasChanged() || $changed;
                $keep[] = $current->id;

                continue;
            }

            $keep[] = $competency->subCompetencies()->create($attributes)->id;
            $changed = true;
        }

        $removed = $competency->subCompetencies()
            ->when($keep !== [], fn ($q) => $q->whereNotIn('id', $keep))
            ->delete();

        return $changed || $removed > 0;
    }

    /**
     * Replace a child list of raw corporate strings with the submitted one,
     * trimmed and de-duplicated, reporting whether that was a change.
     *
     * A list that already reads the same is left alone rather than deleted and
     * rewritten: the rows keep their ids, and an unchanged save stays a no-op
     * all the way down. Order does not distinguish two lists — every screen
     * renders them sorted — so the comparison is on the sets, and a list whose
     * order alone differs keeps the order it already had.
     */
    private function replaceValues(HasMany $relation, string $column, mixed $values): bool
    {
        $clean = collect((array) $values)
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        $current = $relation->pluck($column)->all();
        sort($current);

        $next = $clean->all();
        sort($next);

        if ($current === $next) {
            return false;
        }

        $relation->delete();

        if ($clean->isNotEmpty()) {
            $relation->createMany($clean->map(fn (string $value) => [$column => $value])->all());
        }

        return true;
    }

    /**
     * IDP rows store a master's name verbatim, so a rename has to follow.
     */
    private function cascadeRename(MasterDataType $type, ?string $from, ?string $to): void
    {
        $column = $type->idpColumn();

        if ($column === null || $from === null || $from === $to) {
            return;
        }

        IndividualDevelopmentPlan::where($column, $from)->update([$column => $to]);
    }

    /**
     * The first blocker whose query matches, or null when none do.
     *
     * @param  array<int, array{0: Builder|Relation, 1: string}>  $checks
     */
    private function firstBlocker(array $checks): ?string
    {
        foreach ($checks as [$query, $reason]) {
            if ($query->exists()) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Whether the given competency type is the catch-all "Others".
     */
    private function isOthersType(mixed $id): bool
    {
        if ($id === null || $id === '') {
            return false;
        }

        return CompetencyType::find($id)?->isOthers() ?? false;
    }

    /**
     * @return array<int, int>
     */
    private function intList(mixed $values): array
    {
        return array_values(array_unique(array_map('intval', (array) $values)));
    }

    /**
     * The short code a competency / competency type carries, trimmed: it is
     * unique, and trailing whitespace would make two codes that read alike
     * collide on neither the index nor the eye.
     *
     * @param  array<string, mixed>  $data
     */
    private function code(array $data): ?string
    {
        $code = $this->nullIfBlank($data['code'] ?? null);

        return $code === null ? null : trim($code);
    }

    private function nullIfBlank(?string $value): ?string
    {
        return $value !== null && trim($value) !== '' ? $value : null;
    }
}
