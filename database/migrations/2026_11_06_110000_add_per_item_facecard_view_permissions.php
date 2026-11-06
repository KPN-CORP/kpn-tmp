<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Per-item facecard access, extended to the corporate blocks.
 *
 * Six fields were already revealed one permission at a time (the 9-box
 * mapping, the three succession fields, priority for development, proposed
 * grade). The profile's remaining blocks — the performance grade, formal
 * education, work experience, training history and internal movement — were
 * all-or-nothing: anyone who could open a facecard saw every one of them.
 * Each now has a permission of its own, so a role can be given exactly the
 * parts of a facecard it needs.
 *
 * NOTHING A USER SEES TODAY DISAPPEARS. The five are granted to every role
 * that can currently reach a facecard — the data-access roles that carry
 * `ic_view_facecard` / `pm_view_facecard`, plus the administering roles — so
 * these are knobs to WITHDRAW an item, not a rollout step to turn them on.
 * A role created after this starts without them, which is the point.
 *
 * Goes through the models, not raw SQL: Permission stamps this app's domain on
 * create, Role is the shared (global) table, and givePermissionTo() adds
 * without removing anything another app granted.
 * `database/sql/sys_permission_setup.sql` carries the same rows for a fresh
 * setup.
 */
return new class extends Migration
{
    /** @var array<string, string> name => label */
    private const PERMISSIONS = [
        'view_performance_grade' => 'View Performance Appraisal Grade',
        'view_formal_education' => 'View Formal Education',
        'view_work_experience' => 'View Work Experience',
        'view_training_history' => 'View Training & Certification',
        'view_internal_movement' => 'View Internal Movement',
    ];

    /**
     * Holding any of these means the role can already reach a facecard today,
     * so it keeps seeing everything on one.
     *
     * @var list<string>
     */
    private const IMPLIED_BY = [
        'ic_view_facecard', 'pm_view_facecard',
        'ic_download_facecard', 'pm_download_facecard',
        // The administering roles reach a facecard through their own screens.
        'view_admin_setting', 'view_all_facecard', 'input_competency_assessment',
    ];

    public function up(): void
    {
        $created = [];

        foreach (self::PERMISSIONS as $name => $label) {
            $created[] = Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['label' => $label, 'group' => 'Facecard', 'section' => 'View'],
            );
        }

        // Every role in THIS domain that can already open a facecard. Read
        // through the relation so another app's roles are never touched.
        $roles = Role::with('permissions')->get()
            ->filter(fn (Role $role) => $role->permissions
                ->whereIn('name', self::IMPLIED_BY)
                ->isNotEmpty());

        foreach ($roles as $role) {
            foreach ($created as $permission) {
                $role->givePermissionTo($permission);
            }
        }

        Artisan::call('permission:cache-reset');
    }

    public function down(): void
    {
        // Spatie's delete() detaches it from every role and user first.
        Permission::whereIn('name', array_keys(self::PERMISSIONS))
            ->where('guard_name', 'web')
            ->get()
            ->each(fn (Permission $permission) => $permission->delete());

        Artisan::call('permission:cache-reset');
    }
};
