<?php

namespace Tests\Feature\Http\Controllers\Platform;

use App\Demonstrations\ComparisonStatistics;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Enums\VulnerableModeState;
use App\Http\Controllers\Platform\DashboardController;
use App\Models\AuditLog;
use App\Models\ComparisonRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Super Admin dashboard (`/platform/dashboard`), on the SQLite test database.
 */
class DashboardControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    private function superAdministrator(string $name = 'Platform Owner'): User
    {
        return User::factory()->superAdministrator()->create(['name' => $name]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(AuditAction $action, ?User $actor, ?User $target, array $details = []): AuditLog
    {
        return DB::transaction(fn (): AuditLog => AuditLog::record($action, $actor, $target, $details));
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('platform.dashboard'))->assertRedirect(route('login'));
    }

    /**
     * @return array<string, array{Role}>
     */
    public static function refusedRoles(): array
    {
        return [
            'administrator' => [Role::Administrator],
            'student' => [Role::Student],
        ];
    }

    #[DataProvider('refusedRoles')]
    public function test_administrators_and_students_are_forbidden(Role $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]))->get(route('platform.dashboard'))
            ->assertForbidden()
            ->assertDontSee('Platform overview');
    }

    public function test_the_five_sections_appear_in_the_approved_order_under_one_h1(): void
    {
        $content = $this->actingAs($this->superAdministrator())->get(route('platform.dashboard'))
            ->assertOk()
            ->assertSee('<h1 class="h3 mb-1">Super Admin dashboard</h1>', false)
            ->assertSee('Welcome, Platform Owner.')
            ->assertSeeInOrder([
                '<h2 class="sg-section-title" id="analytics-heading">Comparison analytics</h2>',
                '<h2 class="sg-section-title" id="platform-overview-heading">Platform overview</h2>',
                '<h2 class="sg-section-title" id="account-management-heading">Account management</h2>',
                '<h2 class="sg-section-title" id="recent-activity-heading">Recent administrative activity</h2>',
                '<h2 class="sg-section-title" id="lab-controls-heading">Lab Controls</h2>',
            ], false)
            ->getContent();

        $this->assertSame(1, substr_count($content, '<h1'));
    }

    public function test_analytics_are_system_wide_and_default_to_the_last_30_days(): void
    {
        $superAdministrator = $this->superAdministrator();
        ComparisonRecord::factory()->for(User::factory())->normal()->create(['created_at' => now()->subDays(2)]);
        ComparisonRecord::factory()->for(User::factory())->attackPattern()->create(['created_at' => now()->subDays(10)]);
        ComparisonRecord::factory()->for(User::factory()->administrator())->normal()->create(['created_at' => now()->subDays(20)]);
        ComparisonRecord::factory()->for(User::factory())->normal()->create(['created_at' => now()->subDays(45)]);

        $response = $this->actingAs($superAdministrator)->get(route('platform.dashboard'))->assertOk();

        $this->assertSame(ComparisonStatistics::PERIOD_30_DAYS, $response->viewData('period'));
        $this->assertSame(3, $response->viewData('summary')['total']);
        $this->assertSame(3, $response->viewData('summary')['users']);
        $response->assertSee('<a class="nav-link active" href="'.e(route('platform.dashboard', ['period' => '30'])).'" aria-current="page">Last 30 days</a>', false)
            ->assertSee('Users with comparisons')
            ->assertSee('href="'.e(route('admin.history.index', ['from' => $response->viewData('summary')['from']])).'"', false);

        $allTime = $this->actingAs($superAdministrator)->get(route('platform.dashboard', ['period' => 'all']))->assertOk();
        $this->assertSame(4, $allTime->viewData('summary')['total']);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function invalidQueries(): array
    {
        return [
            'unknown period' => [['period' => '90']],
            'per-user figures' => [['user' => '1']],
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('invalidQueries')]
    public function test_invalid_periods_and_per_user_figures_are_refused(array $query): void
    {
        $this->actingAs($this->superAdministrator())->get(route('platform.dashboard', $query))->assertStatus(422);
    }

    public function test_the_empty_analytics_state_offers_no_demonstration_link_to_a_super_admin(): void
    {
        $this->actingAs($this->superAdministrator())->get(route('platform.dashboard'))
            ->assertOk()
            ->assertSee('No comparisons have been recorded yet.')
            ->assertDontSee('Open demonstrations')
            ->assertDontSee(route('demonstrations.index'));
    }

    public function test_the_administrators_empty_analytics_state_still_offers_demonstrations(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('<p class="text-body-secondary mb-3">Figures appear here after a demonstration comparison is run.</p>', false)
            ->assertSee('<a href="'.route('demonstrations.index').'" class="btn btn-outline-primary btn-sm">Open demonstrations</a>', false);
    }

    public function test_the_platform_overview_counts_every_account_by_role_and_status_without_naming_anyone(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Counted Owner', 'email' => 'counted.owner@example.test']);
        User::factory()->superAdministrator()->inactive()->create(['name' => 'Backup Owner']);
        User::factory()->administrator()->count(2)->create();
        User::factory()->administrator()->inactive()->create(['email' => 'inactive.admin@example.test']);
        User::factory()->count(3)->create();
        User::factory()->inactive()->count(2)->create(['name' => 'Inactive Student']);

        $response = $this->actingAs($superAdministrator)->get(route('platform.dashboard'))->assertOk();

        $counts = $response->viewData('accountCounts');
        $this->assertSame(
            [
                ['role' => Role::SuperAdministrator, 'active' => 1, 'inactive' => 1, 'total' => 2],
                ['role' => Role::Administrator, 'active' => 2, 'inactive' => 1, 'total' => 3],
                ['role' => Role::Student, 'active' => 3, 'inactive' => 2, 'total' => 5],
            ],
            $counts['roles'],
        );
        $this->assertSame(['active' => 6, 'inactive' => 4, 'total' => 10], array_diff_key($counts, ['roles' => true]));
        $this->assertSame(User::query()->count(), $counts['total']);

        $response->assertSeeInOrder([
            'data-account-count="super_administrator"', 'Super Admin accounts', '2', '1 active, 1 inactive',
            'data-account-count="administrator"', 'Administrator accounts', '3', '2 active, 1 inactive',
            'data-account-count="student"', 'Student/Tester accounts', '5', '3 active, 2 inactive',
            'data-account-count="all"', 'All accounts', '10', '6 active, 4 inactive',
        ], false);

        $content = $response->getContent();
        $overview = substr($content, strpos($content, 'id="platform-overview-heading"'), strpos($content, 'id="account-management-heading"') - strpos($content, 'id="platform-overview-heading"'));
        foreach (['Backup Owner', 'Inactive Student', 'counted.owner@example.test', 'inactive.admin@example.test', '@'] as $personal) {
            $this->assertStringNotContainsString($personal, $overview);
        }
    }

    public function test_the_account_counts_come_from_one_grouped_query(): void
    {
        User::factory()->count(5)->create();
        User::factory()->administrator()->count(3)->create();

        DB::flushQueryLog();
        DB::enableQueryLog();
        User::countsByRoleAndStatus();
        DB::disableQueryLog();

        $queries = DB::getQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('group by "role", "is_active"', $queries[0]['query']);
        $this->assertStringNotContainsString('"email"', $queries[0]['query']);
    }

    public function test_the_account_management_cards_link_to_accounts_and_all_history(): void
    {
        $this->actingAs($this->superAdministrator())->get(route('platform.dashboard'))
            ->assertOk()
            ->assertSeeInOrder([
                'id="account-management-heading"',
                'Accounts', 'href="'.route('admin.users.index').'"',
                'All Comparison History', 'href="'.route('admin.history.index').'"',
                'id="recent-activity-heading"',
            ], false);
    }

    public function test_recent_activity_shows_the_ten_newest_entries_in_the_shared_audit_table(): void
    {
        $superAdministrator = $this->superAdministrator();
        $ids = [];
        foreach (range(1, 12) as $minute) {
            $this->travelTo(now()->addMinute());
            $ids[] = $this->record(AuditAction::LabDataReset, $superAdministrator, null)->id;
        }
        $this->travelBack();

        $response = $this->actingAs($superAdministrator)->get(route('platform.dashboard'))->assertOk();

        $this->assertSame(10, DashboardController::RECENT_ACTIVITY_LIMIT);
        $this->assertSame(array_slice(array_reverse($ids), 0, 10), $response->viewData('recentActivity')->pluck('id')->all());
        $content = $response->getContent();
        $this->assertSame(10, substr_count($content, 'data-audit-entry="'));
        $response->assertSee('data-audit-table', false)
            ->assertSee('<caption class="visually-hidden">The most recent audit entries, newest first</caption>', false)
            ->assertSeeInOrder(['id="recent-activity-heading"', 'Lab demonstration data reset', 'href="'.route('platform.audit-log.index').'">View the full audit log</a>'], false)
            ->assertDontSee('data-audit-entry="'.$ids[0].'"', false)
            ->assertDontSee('data-audit-entry="'.$ids[1].'"', false);
    }

    public function test_recent_activity_shows_snapshots_and_fixed_details_without_emails(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Snapshot Owner', 'email' => 'snapshot.owner@example.test']);
        $student = User::factory()->create(['name' => 'Snapshot Student', 'email' => 'snapshot.student@example.test']);
        $this->record(AuditAction::AccountRoleChanged, $superAdministrator, $student, ['from_role' => 'student', 'to_role' => 'administrator']);
        $student->forceFill(['name' => 'Renamed Student'])->save();

        $this->actingAs($superAdministrator)->get(route('platform.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['Snapshot Owner', 'Account role changed', 'Snapshot Student', 'Previous role:', 'Student/Tester', 'New role:', 'Administrator'])
            ->assertDontSee('Renamed Student')
            ->assertDontSee('snapshot.student@example.test')
            ->assertDontSee('to_role');
    }

    public function test_recent_activity_has_an_empty_state(): void
    {
        $this->actingAs($this->superAdministrator())->get(route('platform.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['id="recent-activity-heading"', 'data-audit-empty', 'No administrative actions have been recorded yet.', 'View the full audit log'], false)
            ->assertDontSee('data-audit-table', false);
    }

    /**
     * @return array<string, array{string, bool|null, VulnerableModeState}>
     */
    public static function vulnerableModeStates(): array
    {
        return [
            'outside the local environment' => ['testing', true, VulnerableModeState::NotLocal],
            'local and enabled' => ['local', true, VulnerableModeState::Available],
            'local and disabled' => ['local', false, VulnerableModeState::DisabledByAdministrator],
            'local without a setting' => ['local', null, VulnerableModeState::SettingUnavailable],
        ];
    }

    #[DataProvider('vulnerableModeStates')]
    public function test_the_lab_controls_card_shows_the_actual_vulnerable_mode_state(string $environment, ?bool $enabled, VulnerableModeState $expected): void
    {
        $superAdministrator = $this->superAdministrator();
        $enabled === null
            ? DB::table('lab_control_settings')->delete()
            : DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => $enabled]);
        $this->app->detectEnvironment(fn (): string => $environment);

        $this->actingAs($superAdministrator)->get(route('platform.dashboard'))
            ->assertOk()
            ->assertSeeInOrder([
                'id="lab-controls-heading"',
                'Current state:',
                '<strong data-vulnerable-mode-state="'.$expected->value.'">'.e($expected->label()).'</strong>',
                'href="'.route('admin.lab-controls.show').'"',
            ], false)
            ->assertDontSee('name="vulnerable_mode_enabled"', false);

        // The state does not depend on the role: an administrator's Lab Controls page shows the same.
        $this->actingAs(User::factory()->administrator()->create())->get(route('admin.lab-controls.show'))
            ->assertSee('<dd class="col-sm-8">'.e($expected->label()).'</dd>', false);
    }

    public function test_the_dashboard_link_is_marked_as_the_current_page(): void
    {
        $content = $this->actingAs($this->superAdministrator())->get(route('platform.dashboard'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~aria-current="page"\s+href="'.preg_quote(route('platform.dashboard'), '~').'">Dashboard</a>~', $content);
        $this->assertStringNotContainsString('(current section)', $content);
    }
}
