<?php

namespace Tests\Feature\Http\Middleware;

use App\Demonstrations\LabDemoDataResetter;
use App\Enums\DemonstrationType;
use App\Enums\Role;
use App\Models\ComparisonRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EnsureUserHasRoleTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * GET pages in the `role:administrator` group.
     *
     * @return array<string, array{string}>
     */
    public static function administratorPages(): array
    {
        return [
            'admin dashboard' => ['admin.dashboard'],
            'account list' => ['admin.users.index'],
            'create account form' => ['admin.users.create'],
            'edit account form' => ['admin.users.edit'],
        ];
    }

    /**
     * GET pages in the `role:super_administrator` group.
     *
     * @return array<string, array{string}>
     */
    public static function platformPages(): array
    {
        return [
            'super admin dashboard' => ['platform.dashboard'],
            'audit log' => ['platform.audit-log.index'],
        ];
    }

    /**
     * Every GET page that requires authentication.
     *
     * @return array<string, array{string}>
     */
    public static function protectedPages(): array
    {
        return [
            'dashboard redirect' => ['dashboard'],
            'student dashboard' => ['student.dashboard'],
            ...self::administratorPages(),
            ...self::platformPages(),
        ];
    }

    /**
     * Each Super Admin platform page, opened by each role that may not open it.
     *
     * @return array<string, array{Role, string}>
     */
    public static function platformPagesForOtherRoles(): array
    {
        $cases = [];

        foreach ([Role::Administrator, Role::Student] as $role) {
            foreach (self::platformPages() as $name => [$routeName]) {
                $cases["{$role->value}: {$name}"] = [$role, $routeName];
            }
        }

        return $cases;
    }

    #[DataProvider('platformPagesForOtherRoles')]
    public function test_administrators_and_students_are_forbidden_from_the_platform_pages(Role $role, string $routeName): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => $role]))->get(route($routeName));

        $response->assertForbidden()->assertSee('Access denied');
    }

    #[DataProvider('administratorPages')]
    public function test_administrator_can_open_administrator_page(string $routeName): void
    {
        $administrator = User::factory()->administrator()->create();
        $target = User::factory()->create();

        // Only routes that declare {user} receive it: as a query string it is
        // rejected by the dashboard (DashboardPeriodRequest prohibits `user`).
        $parameters = in_array('user', Route::getRoutes()->getByName($routeName)->parameterNames(), true) ? ['user' => $target] : [];

        $response = $this->actingAs($administrator)->get(route($routeName, $parameters));

        $response->assertOk();
    }

    #[DataProvider('administratorPages')]
    public function test_student_is_forbidden_from_administrator_page(string $routeName): void
    {
        $student = User::factory()->create();
        $target = User::factory()->create();

        $response = $this->actingAs($student)->get(route($routeName, ['user' => $target]));

        $response->assertForbidden()->assertSee('Access denied');
    }

    #[DataProvider('protectedPages')]
    public function test_guest_is_redirected_to_login_from_protected_page(string $routeName): void
    {
        $target = User::factory()->create();

        $response = $this->get(route($routeName, ['user' => $target]));

        $response->assertRedirect(route('login'));
    }

    /**
     * Every authenticated route a Super Admin may not use, including
     * state-changing ones. Super Admins may use their dashboard and the audit
     * log, account management, All History, history records and Lab Controls.
     *
     * @return array<string, array{string, string}>
     */
    public static function routesRefusedToSuperAdmins(): array
    {
        return [
            'student dashboard' => ['get', 'student.dashboard'],
            'admin dashboard' => ['get', 'admin.dashboard'],
            'demonstration list' => ['get', 'demonstrations.index'],
            'demonstration page' => ['get', 'demonstrations.show'],
            'demonstration run' => ['post', 'demonstrations.run'],
            'own history' => ['get', 'history.index'],
        ];
    }

    #[DataProvider('routesRefusedToSuperAdmins')]
    public function test_super_admin_is_forbidden_from_every_route_it_may_not_use(string $method, string $routeName): void
    {
        $this->mock(LabDemoDataResetter::class)->shouldNotReceive('reset');
        $superAdministrator = User::factory()->superAdministrator()->create();
        $target = User::factory()->inactive()->create(['name' => 'Untouched']);
        $record = ComparisonRecord::factory()->create(['user_id' => $target->id]);
        $available = [
            'user' => $target,
            'demonstration' => DemonstrationType::Tautology->value,
            'comparisonRecord' => $record,
        ];
        $parameters = array_intersect_key($available, array_flip(Route::getRoutes()->getByName($routeName)->parameterNames()));

        $response = $this->actingAs($superAdministrator)->call(strtoupper($method), route($routeName, $parameters), [
            'name' => 'Changed',
            'email' => 'changed@example.test',
            'role' => Role::SuperAdministrator->value,
            'password' => 'Valid-Lab-Pass-42!',
            'password_confirmation' => 'Valid-Lab-Pass-42!',
            'vulnerable_mode_enabled' => '0',
            'confirmation' => 'RESET LAB DATA',
            'username' => 'demo.analyst',
        ]);

        $response->assertForbidden()->assertSee('Access denied');
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('comparison_records', 1);
        $target->refresh();
        $this->assertSame('Untouched', $target->name);
        $this->assertSame(Role::Student, $target->role);
        $this->assertFalse($target->is_active);
        $this->assertTrue((bool) DB::table('lab_control_settings')->value('vulnerable_mode_enabled'));
    }

    /**
     * GET pages a Super Admin may open.
     *
     * @return array<string, array{string}>
     */
    public static function superAdministratorPages(): array
    {
        return [
            ...self::platformPages(),
            'account list' => ['admin.users.index'],
            'create account form' => ['admin.users.create'],
            'edit account form' => ['admin.users.edit'],
            'all history' => ['admin.history.index'],
            'history record' => ['history.show'],
            'lab controls' => ['admin.lab-controls.show'],
        ];
    }

    #[DataProvider('superAdministratorPages')]
    public function test_super_admin_can_open_the_pages_it_may_use(string $routeName): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $administrator = User::factory()->administrator()->create();
        $available = [
            'user' => $administrator,
            'comparisonRecord' => ComparisonRecord::factory()->for(User::factory())->create(),
        ];
        $parameters = array_intersect_key($available, array_flip(Route::getRoutes()->getByName($routeName)->parameterNames()));

        $response = $this->actingAs($superAdministrator)->get(route($routeName, $parameters));

        $response->assertOk();
    }

    public function test_super_admin_navigation_links_only_to_the_pages_it_may_open(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();

        $response = $this->actingAs($superAdministrator)->get(route('home'));

        $response->assertOk()
            ->assertSee('Super Admin')
            ->assertSee('href="'.route('platform.dashboard').'">Dashboard</a>', false)
            ->assertSee('Administration')
            ->assertSeeInOrder([
                'href="'.route('admin.history.index').'">All History</a>',
                'href="'.route('admin.lab-controls.show').'">Lab Controls</a>',
                'href="'.route('admin.users.index').'">Accounts</a>',
                'href="'.route('platform.audit-log.index').'">Audit Log</a>',
            ], false)
            ->assertDontSee('>Demonstrations</a>', false)
            ->assertDontSee(route('demonstrations.index'))
            ->assertDontSee(route('admin.dashboard'))
            ->assertDontSee(route('student.dashboard'))
            ->assertDontSee('href="'.route('history.index').'"', false);
    }

    /**
     * @return array<string, array{Role, string}>
     */
    public static function otherRolesNavigation(): array
    {
        return [
            'administrator' => [Role::Administrator, 'admin.dashboard'],
            'student' => [Role::Student, 'student.dashboard'],
        ];
    }

    #[DataProvider('otherRolesNavigation')]
    public function test_other_roles_keep_their_navigation_without_platform_links(Role $role, string $dashboardRoute): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => $role]))->get(route('home'));

        $response->assertOk()
            ->assertSee('href="'.route($dashboardRoute).'">Dashboard</a>', false)
            ->assertSee('href="'.route('demonstrations.index').'">Demonstrations</a>', false)
            ->assertSee('href="'.route('history.index').'">History</a>', false)
            ->assertDontSee('Audit Log')
            ->assertDontSee(route('platform.dashboard'))
            ->assertDontSee(route('platform.audit-log.index'));
    }

    public function test_student_can_open_the_student_dashboard(): void
    {
        $student = User::factory()->create();

        $response = $this->actingAs($student)->get(route('student.dashboard'));

        $response->assertOk()->assertSee('Student/Tester dashboard');
    }

    public function test_administrator_is_forbidden_from_the_student_dashboard(): void
    {
        $administrator = User::factory()->administrator()->create();

        $response = $this->actingAs($administrator)->get(route('student.dashboard'));

        $response->assertForbidden();
    }

    public function test_student_navigation_does_not_link_to_account_management(): void
    {
        $student = User::factory()->create();

        $response = $this->actingAs($student)->get(route('student.dashboard'));

        $response->assertOk()->assertDontSee(route('admin.users.index'));
    }
}
