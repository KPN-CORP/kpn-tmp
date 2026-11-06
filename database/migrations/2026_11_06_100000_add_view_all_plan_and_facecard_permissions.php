<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Register the two Administration screens that show EVERY employee — the
 * company-wide Development Plan and Facecard lists — in the shared permission
 * database, and hand them to the roles that administer the app.
 *
 * They exist because "team" stopped meaning "everything my role reaches":
 * My Account › Team now lists the people a user actually manages, so the wide
 * view needed a home of its own rather than hiding under a heading that
 * promised a manager their own reports.
 *
 * Holding one does NOT mean seeing the whole company: both screens still run
 * through EmployeeScopeService, so a business-unit admin sees their unit.
 *
 * Goes through the models, not raw SQL: Permission stamps this app's domain on
 * create, and Role is the shared (global) table, so only roles matched by name
 * are touched and givePermissionTo() adds without removing anything another app
 * granted. `database/sql/sys_permission_setup.sql` carries the same rows for a
 * fresh setup.
 */
return new class extends Migration
{
    /** @var array<string, string> name => label */
    private const PERMISSIONS = [
        'view_all_idp' => 'View All Employee Development Plans',
        'view_all_facecard' => 'View All Employee Facecards',
    ];

    private const ROLES = ['Superadmin', 'Admin'];

    public function up(): void
    {
        $roles = Role::whereIn('name', self::ROLES)->get();

        foreach (self::PERMISSIONS as $name => $label) {
            $permission = Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['label' => $label, 'group' => 'Admin', 'section' => 'View'],
            );

            $roles->each(fn (Role $role) => $role->givePermissionTo($permission));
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
