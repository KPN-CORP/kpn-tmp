<?php

namespace App\Http\Controllers;

use App\Models\BusinessUnit;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\FacecardVisibility;
use App\Support\AccessCache;
use App\Support\PermissionDomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    /** Seeded roles that must not be deleted. */
    private const PROTECTED_ROLES = ['Superadmin', 'Superior', 'Admin', User::BASELINE_ROLE];

    /** The permission group that belongs on the Data Access tab. */
    private const DATA_ACCESS_GROUP = 'Data Access Permission';

    public function index(): Response
    {
        // Only this app's roles. The permission DB is shared, so without this the
        // screen lists every other HCIS app's roles as well — rows with no
        // permissions of ours but real members, which is what made Role
        // Management read as "mixed with another system".
        $roleModels = Role::ofThisApp()->with('permissions:id,name')->orderBy('name')->get();
        // Data-access roles auto-apply by scope, so they carry no member list.
        $membersByRole = $this->membersByRole($roleModels->reject(fn (Role $role) => $role->is_data_access));

        $roles = $roleModels
            ->map(fn (Role $role) => [
                'id' => $role->id,
                'name' => $role->name,
                'business_unit' => $role->business_unit ?? [],
                'company' => $role->company ?? [],
                'location' => $role->location ?? [],
                'permissions' => $role->permissions->pluck('name'),
                // Basic roles list their assigned members (employee ids, which
                // the form posts back), plus a label for each so the picker can
                // name them without shipping every user.
                'members' => collect($membersByRole[$role->id] ?? [])->pluck('value')->values(),
                'member_options' => array_values($membersByRole[$role->id] ?? []),
                'protected' => $this->isProtected($role),
                'default' => $this->isDefaultRole($role),
                'is_data_access' => (bool) $role->is_data_access,
            ]);

        $permissions = Permission::orderBy('group')->orderBy('section')->orderBy('name')->get();

        return Inertia::render('Admin/Roles', [
            'roles' => $roles,
            // Functional permissions (everything except the Data Access group) for
            // the Permissions tab, grouped by group.
            'permissionGroups' => $permissions
                ->where('group', '!=', self::DATA_ACCESS_GROUP)
                ->groupBy('group')
                ->map(fn ($group) => $group->map(fn ($p) => [
                    'name' => $p->name,
                    'label' => $p->label ?? $p->name,
                    'section' => $p->section ?? '',
                ])),
            // The Data Access capabilities for the Data Access tab.
            'dataAccessPermissions' => $permissions
                ->where('group', self::DATA_ACCESS_GROUP)
                ->map(fn ($p) => [
                    'name' => $p->name,
                    'label' => $p->label ?? $p->name,
                    'section' => $p->section ?? '',
                ])->values(),
            // The per-item facecard gates, offered on the Data Access drawer
            // as well. A data-access role says WHOSE records a user reaches;
            // these say WHICH PARTS of a facecard they see, and the two are
            // configured together in practice. They keep their place in the
            // Facecard group on the Permissions tab — this is a second way in
            // to the same permissions, not a move, so no role loses a grant.
            'facecardItemPermissions' => $permissions
                ->whereIn('name', FacecardVisibility::viewPermissions())
                ->map(fn ($p) => [
                    'name' => $p->name,
                    'label' => $p->label ?? $p->name,
                    'section' => $p->section ?? '',
                ])->values(),
            'scopeOptions' => $this->scopeOptions(),
        ]);
    }

    /**
     * Live search for the member picker. The user table holds every corporate
     * account (thousands), so it is searched on demand rather than shipped
     * with the page.
     */
    public function searchUsers(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        $users = User::whereNotNull('employee_id')
            ->when($term !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('employee_id', 'like', "%{$term}%")
                ->orWhere('name', 'like', "%{$term}%")))
            ->orderBy('name')
            ->limit(30)
            ->get(['employee_id', 'name']);

        return response()->json($users->map(fn (User $u) => $this->memberOption($u))->values());
    }

    /** @return array{value: string, label: string} */
    private function memberOption(User $user): array
    {
        return ['value' => (string) $user->employee_id, 'label' => "{$user->name} ({$user->employee_id})"];
    }

    /**
     * Every given role's members as picker options, keyed by role id — read in
     * two queries (one pivot read, one user read) rather than two per role. The
     * pivot is on the shared permission DB, where each round trip is slow.
     *
     * @param  Collection<int, Role>  $roles
     * @return array<int|string, array<int, array{value: string, label: string}>>
     */
    private function membersByRole(Collection $roles): array
    {
        if ($roles->isEmpty()) {
            return [];
        }

        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key');

        $pivot = DB::connection($roles->first()->getConnectionName())
            ->table(config('permission.table_names.model_has_roles'))
            ->whereIn($roleKey, $roles->modelKeys())
            ->where('model_type', (new User)->getMorphClass())
            ->get([$roleKey, $modelKey]);

        $users = User::whereIn((new User)->getKeyName(), $pivot->pluck($modelKey)->unique())
            ->whereNotNull('employee_id')
            ->orderBy('name')
            ->get([(new User)->getKeyName(), 'employee_id', 'name'])
            ->keyBy(fn (User $u) => $u->getKey());

        $userIdsByRole = $pivot->groupBy($roleKey)
            ->map(fn (Collection $rows) => $rows->pluck($modelKey)->flip());

        return $roles->mapWithKeys(fn (Role $role) => [
            $role->id => $users
                ->filter(fn (User $u) => isset($userIdsByRole[$role->id][$u->getKey()]))
                ->map(fn (User $u) => $this->memberOption($u))
                ->values()
                ->all(),
        ])->all();
    }

    /**
     * Distinct business unit / company / location values to scope a role by.
     *
     * @return array<string, array<int, string>>
     */
    private function scopeOptions(): array
    {
        // Business units come from the corporate master, so a role can be
        // scoped to a unit before anyone is filed under it. Company and
        // location have no master of their own, so they stay derived from the
        // employee table.
        $businessUnits = BusinessUnit::names();

        try {
            return [
                'businessUnits' => $businessUnits,
                'companies' => Employee::whereNotNull('company_name')->distinct()->orderBy('company_name')->pluck('company_name')->all(),
                'locations' => Employee::whereNotNull('office_area')->distinct()->orderBy('office_area')->pluck('office_area')->all(),
            ];
        } catch (\Throwable $e) {
            return ['businessUnits' => $businessUnits, 'companies' => [], 'locations' => []];
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateRole($request);
        $isData = (bool) ($data['is_data_access'] ?? false);

        // One transaction on the role's own connection (the shared permission
        // DB), so a failure part-way never leaves a role without its
        // permissions or members.
        $role = DB::connection((new Role)->getConnectionName())->transaction(function () use ($data, $isData) {
            $role = Role::create([
                'name' => $data['name'],
                'guard_name' => 'web',
                'business_unit' => $data['business_unit'] ?? [],
                'company' => $data['company'] ?? [],
                'location' => $data['location'] ?? [],
                'is_data_access' => $isData,
            ]);

            $role->syncPermissions($data['permissions'] ?? []);

            // Data-access roles auto-apply by scope; only basic roles carry members.
            if (! $isData) {
                $this->syncMembers($role, $data['members'] ?? []);
            }

            return $role;
        });

        // Cached permission names and data-access roles are now stale.
        AccessCache::flush();

        return back()->with('success', "Role \"{$role->name}\" created.");
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        $this->assertOurs($role);

        $isDefault = $this->isDefaultRole($role);
        // A role's kind (basic vs data-access) is fixed once created.
        $isData = (bool) $role->is_data_access;
        $data = $this->validateRole($request, $role);

        DB::connection($role->getConnectionName())->transaction(function () use ($role, $data, $isData, $isDefault) {
            $role->update([
                // The default role's name is referenced elsewhere
                // (User::BASELINE_ROLE), so it must not be renamed.
                'name' => $isDefault ? $role->name : $data['name'],
                'business_unit' => $data['business_unit'] ?? [],
                'company' => $data['company'] ?? [],
                'location' => $data['location'] ?? [],
            ]);

            $role->syncPermissions($data['permissions'] ?? []);

            if (! $isData) {
                $this->syncMembers($role, $data['members'] ?? []);
            }
        });

        // Cached permission names and data-access roles are now stale.
        AccessCache::flush();

        return back()->with('success', "Role \"{$role->name}\" updated.");
    }

    public function destroy(Role $role): RedirectResponse
    {
        $this->assertOurs($role);

        if ($this->isProtected($role)) {
            return back()->with('error', "The \"{$role->name}\" role cannot be deleted.");
        }

        // Roles are shared by every app on the permission DB. One that also
        // carries another app's permissions belongs to that app too, and
        // deleting it here would take it away from them.
        if ($this->usedByOtherApps($role)) {
            return back()->with('error', "The \"{$role->name}\" role is also used by another application and cannot be deleted here.");
        }

        $role->delete();

        // Cached permission names and data-access roles are now stale.
        AccessCache::flush();

        return back()->with('success', 'Role deleted.');
    }

    /**
     * Built-in roles. Compared case-insensitively: role names are shared across
     * apps under a case-insensitive collation, so "Superadmin" is stored as
     * extra-miles' "superadmin".
     */
    private function isProtected(Role $role): bool
    {
        foreach (self::PROTECTED_ROLES as $name) {
            if (strcasecmp($role->name, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the role holds another domain's permissions. Read from the pivot
     * directly, since the role's permissions() relation only sees this app's.
     */
    private function usedByOtherApps(Role $role): bool
    {
        return DB::connection($role->getConnectionName())
            ->table(config('permission.table_names.role_has_permissions').' as rp')
            ->join(config('permission.table_names.permissions').' as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role_id', $role->getKey())
            ->where(fn ($q) => $q->whereNull('p.domain_id')->orWhere('p.domain_id', '!=', PermissionDomain::id()))
            ->exists();
    }

    /**
     * The auto-provisioned baseline role: undeletable, and its membership is not
     * managed by hand (granted on login instead).
     */
    private function isDefaultRole(Role $role): bool
    {
        return $role->name === User::BASELINE_ROLE;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRole(Request $request, ?Role $role = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique(Role::class, 'name')->ignore($role?->id)],
            'business_unit' => ['nullable', 'array'],
            'company' => ['nullable', 'array'],
            'location' => ['nullable', 'array'],
            'is_data_access' => ['boolean'],
            // At least one, because a permission of ours is what marks a role as
            // belonging to this app (Role::scopeOfThisApp). A role saved with
            // none would vanish from this screen the moment it was created,
            // leaving a row only the database could reach.
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string', Rule::exists(Permission::class, 'name')->where('domain_id', PermissionDomain::id())],
            'members' => ['nullable', 'array'],
            'members.*' => ['string'],
        ], [
            'permissions.required' => 'Pick at least one permission — a role with none does nothing in this application.',
            'permissions.min' => 'Pick at least one permission — a role with none does nothing in this application.',
        ]);
    }

    /**
     * Refuse to touch a role that is not this app's.
     *
     * The route binds any row in the shared table, so without this an id typed
     * into the URL would edit or delete another application's role even though
     * the screen no longer lists it.
     */
    private function assertOurs(Role $role): void
    {
        abort_unless($role->belongsToThisApp(), 404);
    }

    /**
     * Make exactly the given employees hold this role (matching existing users only).
     *
     * @param  array<int, string>  $employeeIds
     */
    private function syncMembers(Role $role, array $employeeIds): void
    {
        // Accounts that should hold the role (only users that actually exist).
        $targetUsers = User::whereIn('employee_id', $employeeIds)->get();

        // Drop the role from current holders no longer selected. The current
        // holders are read from the pivot directly (see userIdsWithRole).
        $staleIds = $this->userIdsWithRole($role)->diff($targetUsers->modelKeys());
        if ($staleIds->isNotEmpty()) {
            User::whereIn((new User)->getKeyName(), $staleIds->all())->get()
                ->each->removeRole($role);
        }

        // Grant it to the selected users. assignRole runs its pivot query on the
        // role's connection, so this works even though User is on kpncorp.
        $targetUsers->each(fn (User $user) => $user->assignRole($role));
    }

    /**
     * Primary keys of the users currently holding this role, read straight from
     * the pivot on the role's connection (mysql).
     *
     * User lives on the kpncorp connection while roles and the model_has_roles
     * pivot live on mysql, so Spatie's User::role() scope — a whereHas that
     * correlates a kpncorp query against mysql tables — cannot be resolved by
     * MySQL (see CLAUDE.md). Reading the pivot directly avoids the cross-DB join.
     *
     * @return Collection<int, int|string>
     */
    private function userIdsWithRole(Role $role): Collection
    {
        return DB::connection($role->getConnectionName())
            ->table(config('permission.table_names.model_has_roles'))
            ->where(config('permission.column_names.role_pivot_key') ?: 'role_id', $role->getKey())
            ->where('model_type', (new User)->getMorphClass())
            ->pluck(config('permission.column_names.model_morph_key'));
    }
}
