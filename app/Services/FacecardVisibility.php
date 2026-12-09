<?php

namespace App\Services;

use App\Models\CompetencyAssessment;
use App\Models\ResultSummary;
use App\Models\User;
use App\Support\AccessCache;
use Illuminate\Support\Collection;

/**
 * Which of the facecard's restricted fields a user may see.
 *
 * Each field is revealed by its own `view_*` permission. The matching `input_*`
 * permission implies it, because the input drawer is seeded from the stored
 * value — someone who may edit a field has to be able to read it, or saving
 * would silently overwrite what they could not see.
 *
 * The fields are stripped on the SERVER (profile props, the single PDF and the
 * bulk zip), not merely hidden in the Vue, so a withheld value never leaves the
 * app. Data Access roles (applied by scope) set the default; a role the user is
 * a member of that ticks any facecard item overrides it - see resolve().
 * Everything else on the facecard is governed by the data-access permissions
 * (`ic_*` / `pm_*`) as before.
 */
final class FacecardVisibility
{
    /** field => the permissions that reveal it (any one is enough). */
    public const FIELDS = [
        'nine_box' => ['view_year_on_year', 'input_year_on_year'],
        'critical_position' => ['view_critical_position', 'input_successor_position'],
        'successor_type' => ['view_successor_type', 'input_successor_position'],
        'successor_position' => ['view_successor_position', 'input_successor_position'],
        'priority_dev' => ['view_priority_dev', 'input_competency_assessment'],
        'proposed_grade' => ['view_proposed_grade', 'input_competency_assessment'],
        // The corporate profile blocks. Each is a whole table on the profile,
        // withheld as a block rather than row by row.
        'performance_grade' => ['view_performance_grade'],
        'formal_education' => ['view_formal_education'],
        'work_experience' => ['view_work_experience'],
        'training_history' => ['view_training_history'],
        'internal_movement' => ['view_internal_movement'],
    ];

    /**
     * The `view_*` half of {@see FIELDS}: the permissions that exist purely to
     * reveal a facecard item. The `input_*` ones are left out — they are
     * editing rights that happen to imply the read, and offering them as
     * "show this item" would grant far more than it says.
     *
     * @return list<string>
     */
    public static function viewPermissions(): array
    {
        return collect(self::FIELDS)
            ->flatten()
            ->filter(fn (string $name) => str_starts_with($name, 'view_'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, bool> field => visible
     */
    public static function for(?User $user): array
    {
        if ($user === null) {
            return array_map(fn () => false, self::FIELDS);
        }

        return self::resolve(self::ownPermissions($user), self::dataRolePermissions($user));
    }

    /**
     * Which items are visible, given the user's OWN permissions (member roles
     * plus direct grants) and those of the Data Access roles applying to them.
     *
     * The Data Access roles are the DEFAULT. As soon as one of the user's own
     * roles ticks at least one facecard item, the user's own roles decide
     * every item on their own and the default is ignored - so a role can
     * withhold an item the default would show. A role that ticks no item at
     * all (an import or settings role) leaves the default alone.
     *
     * @param  list<string>  $own
     * @param  list<string>  $fromDataRoles
     * @return array<string, bool> field => visible
     */
    public static function resolve(array $own, array $fromDataRoles): array
    {
        $rolesDecide = array_intersect(self::viewPermissions(), $own) !== [];
        $granted = $rolesDecide ? $own : array_merge($own, $fromDataRoles);

        return array_map(
            fn (array $permissions) => array_intersect($permissions, $granted) !== [],
            self::FIELDS,
        );
    }

    /**
     * @return list<string>
     */
    private static function ownPermissions(User $user): array
    {
        // Same key and value the Inertia middleware caches the shared
        // `permissions` list under, so the two can never disagree.
        return AccessCache::remember(
            'permissions:'.$user->getKey(),
            fn () => $user->getAllPermissions()->pluck('name')->values()->all(),
        );
    }

    /**
     * The items granted by Data Access roles. Those roles have no members -
     * they apply to every user whose own employee record falls in their scope
     * ({@see EmployeeScopeService::effectiveDataPermissions()}) - so
     * `$user->canAny()` never sees them. Without this, the items ticked on the
     * baseline "Employee (Self-Service)" role reached nobody, and an ordinary
     * employee's own facecard showed no education, experience, training,
     * movement or appraisal grade.
     *
     * @return list<string>
     */
    private static function dataRolePermissions(User $user): array
    {
        try {
            return app(EmployeeScopeService::class)->effectiveDataPermissions($user);
        } catch (\Throwable) {
            // kpncorp or the permission DB unreachable: fall back to the
            // user's own roles rather than failing the page.
            return [];
        }
    }

    /**
     * Blank the 9-box mapping (potential + talent box) on each appraisal, and
     * the corporate performance grade. They are separate items: the mapping is
     * this app's, the grade is the corporate appraisal's, and a role may well
     * be allowed one without the other.
     *
     * @param  array<string, bool>  $visible
     */
    public static function appraisals(Collection $appraisals, array $visible): Collection
    {
        $hideBox = ! ($visible['nine_box'] ?? false);
        $hideGrade = ! ($visible['performance_grade'] ?? false);

        if (! $hideBox && ! $hideGrade) {
            return $appraisals;
        }

        return $appraisals->map(function ($a) use ($hideBox, $hideGrade) {
            $blank = array_merge(
                $hideBox ? ['potential' => null, 'talent_box' => null] : [],
                $hideGrade ? ['grade' => null] : [],
            );

            if (is_array($a)) {
                return array_merge($a, $blank);
            }

            foreach ($blank as $field => $value) {
                $a->{$field} = $value;
            }

            return $a;
        });
    }

    /**
     * A corporate profile table, withheld as a whole.
     *
     * @param  array<string, bool>  $visible
     */
    public static function block(mixed $rows, array $visible, string $field): mixed
    {
        return ($visible[$field] ?? false) ? $rows : collect();
    }

    /**
     * @param  Collection<int, CompetencyAssessment>  $assessments
     * @param  array<string, bool>  $visible
     * @return Collection<int, CompetencyAssessment>
     */
    public static function assessments(Collection $assessments, array $visible): Collection
    {
        return $assessments->each(function (CompetencyAssessment $a) use ($visible) {
            if (! $visible['proposed_grade']) {
                $a->proposed_grade = null;
            }
            if (! $visible['priority_dev']) {
                $a->priority_for_development = null;
            }
        });
    }

    /**
     * @param  array<string, bool>  $visible
     */
    public static function resultSummary(?ResultSummary $summary, array $visible): ?ResultSummary
    {
        if (! $summary) {
            return null;
        }

        foreach ([
            'critical_position' => 'critical_position',
            'successor_type' => 'successor_type',
            'successor_position' => 'successor_to_position',
        ] as $field => $column) {
            if (! $visible[$field]) {
                $summary->{$column} = null;
            }
        }

        return $summary;
    }
}
