<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Register `edit_assessment_idp` — change or remove the IDP plans a
 * competency assessment created — in the shared permission database, and
 * hand it to the roles that administer assessments.
 *
 * Same approach as `add_manage_matrix_grade_permission`: through the models,
 * so the permission is stamped with this app's domain and givePermissionTo()
 * only adds. `database/sql/sys_permission_setup.sql` carries the same row.
 */
return new class extends Migration
{
    private const NAME = 'edit_assessment_idp';

    private const ROLES = ['Superadmin', 'Admin'];

    public function up(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => self::NAME, 'guard_name' => 'web'],
            ['label' => 'Edit IDP Plans from Competency Assessment', 'group' => 'Facecard', 'section' => 'Input'],
        );

        Role::whereIn('name', self::ROLES)->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        Artisan::call('permission:cache-reset');
    }

    public function down(): void
    {
        Permission::where('name', self::NAME)->where('guard_name', 'web')->first()?->delete();

        Artisan::call('permission:cache-reset');
    }
};
