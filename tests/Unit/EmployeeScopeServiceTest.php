<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\EmployeeScopeService;
use App\Support\AccessCache;
use Illuminate\Database\Eloquent\Builder;
use Tests\TestCase;

/**
 * Who may see which employees for a data-access capability (here, the IDP):
 * Superadmin sees everyone; a scoped basic role sees its scope; a data-access
 * role that applies to the user grants their own record (ic_*) and/or their
 * team (pm_*); anyone reached by none of these sees nothing.
 *
 * No database: the data-access role list is primed into the cache it is read
 * from, the user's roles and corporate record are set in memory, and each case
 * asserts on the query the service BUILDS rather than running it.
 */
class EmployeeScopeServiceTest extends TestCase
{
    private const SELF = 'E100';

    /**
     * @param  list<array{business_unit?: list<string>, company?: list<string>, location?: list<string>, permissions: list<string>}>  $dataRoles
     * @param  list<Role>  $roles  the user's assigned (basic) roles
     * @param  list<int>|null  $ourRoleIds  role ids this app owns (default: all of $roles)
     */
    private function scenario(
        array $dataRoles,
        array $roles = [],
        string $unit = 'Plantations',
        string $team = 'E200|E201',
        ?array $ourRoleIds = null,
    ): array {
        AccessCache::flush();
        AccessCache::remember('data-access-roles', fn () => array_map(fn (array $r) => $r + [
            'business_unit' => [], 'company' => [], 'location' => [],
        ], $dataRoles));
        // Which roles belong to this app. Primed, like the list above, so the
        // service never reaches the shared permission DB; by default every role
        // the scenario hands the user is one of ours. Pass $ourRoleIds to make a
        // role foreign (another HCIS app's), which must shape nothing here.
        AccessCache::remember(
            'role-ids-of-this-app',
            fn () => $ourRoleIds ?? array_map(fn (Role $r) => $r->id, $roles),
        );

        $user = (new User)->forceFill(['id' => 1, 'employee_id' => self::SELF]);
        $user->setRelation('roles', collect($roles));

        $employee = (new Employee)->forceFill([
            'employee_id' => self::SELF,
            'group_company' => $unit,
            'company_name' => 'PT One',
            'office_area' => 'Jakarta',
            // Read by reporteeIds() before it would fall back to a query.
            'direct_reportee_employee_id' => $team,
        ]);

        $scope = new EmployeeScopeService;
        $memo = new \ReflectionProperty($scope, 'employees');
        $memo->setValue($scope, [self::SELF => $employee]);

        return [$scope, $user];
    }

    /** Roles need an id: which app a role belongs to is decided by id. */
    private int $nextRoleId = 1;

    private function role(string $name, array $attributes = []): Role
    {
        return (new Role)->forceFill(array_merge(
            ['id' => $this->nextRoleId++, 'name' => $name, 'is_data_access' => false],
            $attributes,
        ));
    }

    private function idp(EmployeeScopeService $scope, User $user): Builder
    {
        return $scope->accessibleQuery($user, ...EmployeeScopeService::IDP_VIEW);
    }

    public function test_superadmin_sees_everyone_whatever_the_spelling(): void
    {
        [$scope, $user] = $this->scenario([['permissions' => ['ic_view_idp']]], [$this->role('superadmin')]);

        $query = $this->idp($scope, $user);

        $this->assertStringNotContainsString('where', strtolower($query->toSql()));
    }

    public function test_superadmin_without_the_own_record_permission_sees_everyone_else(): void
    {
        [$scope, $user] = $this->scenario([['permissions' => ['pm_view_idp']]], [$this->role('Superadmin')]);

        $query = $this->idp($scope, $user);

        $this->assertStringContainsString('!=', $query->toSql());
        $this->assertSame([self::SELF], $query->getBindings());
    }

    public function test_nobody_reached_sees_nothing(): void
    {
        [$scope, $user] = $this->scenario([]);

        $this->assertStringContainsString('1 = 0', $this->idp($scope, $user)->toSql());
    }

    public function test_an_unscoped_data_role_grants_the_own_record(): void
    {
        [$scope, $user] = $this->scenario([['permissions' => ['ic_view_idp']]]);

        $query = $this->idp($scope, $user);

        $this->assertSame([self::SELF], $query->getBindings());
    }

    public function test_the_people_manager_capability_grants_the_team(): void
    {
        [$scope, $user] = $this->scenario([['permissions' => ['pm_view_idp']]]);

        $this->assertEqualsCanonicalizing(['E200', 'E201'], $this->idp($scope, $user)->getBindings());
    }

    public function test_team_access_with_no_team_sees_nothing(): void
    {
        // Regression: the team source added no clause when the user has no
        // reportees, and the empty nested where() matched EVERY employee — so
        // unticking ic_view_* still showed the user their own record.
        [$scope, $user] = $this->scenario([['permissions' => ['pm_view_idp', 'pm_view_facecard']]]);
        (new \ReflectionProperty($scope, 'teams'))->setValue($scope, [1 => []]);

        $this->assertStringContainsString('1 = 0', $this->idp($scope, $user)->toSql());
        $this->assertStringContainsString(
            '1 = 0',
            $scope->accessibleQuery($user, 'ic_view_facecard', 'pm_view_facecard')->toSql(),
        );
    }

    public function test_team_access_lets_a_manager_see_but_not_manage(): void
    {
        // pm_view_idp reaches L1 and L2 reports alike; managing a plan is for
        // layer 1 only, so the "may manage" form of the query leaves the team out.
        //
        // Confirmed with the client on 2026-11-05, after testing feedback asked
        // why a manager could not edit a subordinate's plan: L1 only, deliberately.
        // Do not widen this to every direct manager without asking again.
        [$scope, $user] = $this->scenario([['permissions' => ['pm_view_idp']]]);

        $this->assertEqualsCanonicalizing(['E200', 'E201'], $this->idp($scope, $user)->getBindings());
        $this->assertStringContainsString(
            '1 = 0',
            $scope->accessibleQuery($user, ...[...EmployeeScopeService::IDP_VIEW, false])->toSql(),
        );
    }

    public function test_without_the_team_the_own_record_is_still_managed(): void
    {
        [$scope, $user] = $this->scenario([['permissions' => ['ic_view_idp', 'pm_view_idp']]]);

        $query = $scope->accessibleQuery($user, ...[...EmployeeScopeService::IDP_VIEW, false]);

        $this->assertSame([self::SELF], $query->getBindings());
    }

    public function test_a_data_role_scoped_elsewhere_does_not_apply(): void
    {
        [$scope, $user] = $this->scenario([['business_unit' => ['Property'], 'permissions' => ['ic_view_idp', 'pm_view_idp']]]);

        $this->assertSame([], $scope->effectiveDataPermissions($user));
        $this->assertStringContainsString('1 = 0', $this->idp($scope, $user)->toSql());
    }

    public function test_a_scoped_data_role_applies_only_when_every_dimension_matches(): void
    {
        [$scope, $user] = $this->scenario([
            ['business_unit' => ['Plantations'], 'company' => ['PT One'], 'permissions' => ['ic_view_idp']],
            ['business_unit' => ['Plantations'], 'company' => ['PT Two'], 'permissions' => ['pm_view_idp']],
        ]);

        $this->assertSame(['ic_view_idp'], $scope->effectiveDataPermissions($user));
    }

    public function test_a_scoped_basic_role_sees_its_scope(): void
    {
        [$scope, $user] = $this->scenario([], [$this->role('HC Site Cement', ['business_unit' => ['Cement']])]);

        $query = $this->idp($scope, $user);

        $this->assertStringContainsString('group_company', $query->toSql());
        $this->assertSame(['Cement'], $query->getBindings());
    }

    public function test_a_basic_role_without_a_scope_does_not_widen_visibility(): void
    {
        [$scope, $user] = $this->scenario([], [$this->role('Admin')]);

        $this->assertStringContainsString('1 = 0', $this->idp($scope, $user)->toSql());
    }

    /**
     * The permission DB is shared and a role carries no owning app, so a user
     * may hold roles belonging to another HCIS app. One of those must not widen
     * what this app shows them, however it is scoped.
     */
    public function test_another_apps_scoped_role_is_ignored(): void
    {
        $foreign = $this->role('EM - Tim Corcom', ['business_unit' => ['Cement']]);

        [$scope, $user] = $this->scenario([], [$foreign], ourRoleIds: []);

        $query = $this->idp($scope, $user);

        $this->assertStringContainsString('1 = 0', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    public function test_the_idp_view_capabilities_are_the_ones_the_screen_uses(): void
    {
        $this->assertSame(['ic_view_idp', 'pm_view_idp'], EmployeeScopeService::IDP_VIEW);
    }
}
