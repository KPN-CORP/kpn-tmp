<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Register `manage_matrix_grade` (Facecard Settings -> Matrix Grade) in the
 * shared permission database and hand it to the roles that manage the app's
 * settings.
 *
 * Goes through the models, not raw SQL: Permission stamps this app's domain on
 * create, and Role is the shared (global) table, so only roles matched by name
 * are touched and givePermissionTo() adds without removing anything another
 * app granted. `database/sql/sys_permission_setup.sql` carries the same row
 * for a fresh setup.
 */
return new class extends Migration
{
    private const NAME = 'manage_matrix_grade';

    private const ROLES = ['Superadmin', 'Admin'];

    public function up(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => self::NAME, 'guard_name' => 'web'],
            ['label' => 'Manage Matrix Grade', 'group' => 'Facecard Settings', 'section' => 'Manage'],
        );

        Role::whereIn('name', self::ROLES)->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        Artisan::call('permission:cache-reset');
    }

    public function down(): void
    {
        // Spatie's delete() detaches it from every role and user first.
        Permission::where('name', self::NAME)->where('guard_name', 'web')->first()?->delete();

        Artisan::call('permission:cache-reset');
    }
};
