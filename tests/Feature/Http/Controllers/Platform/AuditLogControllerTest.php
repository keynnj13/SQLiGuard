<?php

namespace Tests\Feature\Http\Controllers\Platform;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Http\Controllers\Platform\AuditLogController;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Super Admin's read-only audit log page (`/platform/audit-log`).
 * Entries are written through AuditLog::record() on the SQLite test database.
 */
class AuditLogControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(AuditAction $action, ?User $actor, ?User $target, array $details = []): AuditLog
    {
        return DB::transaction(fn (): AuditLog => AuditLog::record($action, $actor, $target, $details));
    }

    private function superAdministrator(string $name = 'Platform Owner'): User
    {
        return User::factory()->superAdministrator()->create(['name' => $name]);
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('platform.audit-log.index'))->assertRedirect(route('login'));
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
        $this->record(AuditAction::LabDataReset, User::factory()->administrator()->create(['name' => 'Hidden Actor']), null);

        $this->actingAs(User::factory()->create(['role' => $role]))->get(route('platform.audit-log.index'))
            ->assertForbidden()
            ->assertSee('Access denied')
            ->assertDontSee('Hidden Actor');
    }

    #[DataProvider('refusedRoles')]
    public function test_administrators_and_students_see_no_audit_log_link(Role $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]))->get(route('home'))
            ->assertOk()
            ->assertDontSee('Audit Log')
            ->assertDontSee(route('platform.audit-log.index'));
    }

    public function test_a_super_admin_opens_the_empty_audit_log(): void
    {
        $this->actingAs($this->superAdministrator())->get(route('platform.audit-log.index'))
            ->assertOk()
            ->assertSee('<h1 class="h3 mb-1">Audit Log</h1>', false)
            ->assertSee('data-audit-empty', false)
            ->assertSee('No administrative actions have been recorded yet.')
            ->assertDontSee('data-audit-table', false);
    }

    public function test_the_audit_log_link_is_shown_to_a_super_admin_and_marked_on_the_page(): void
    {
        $content = $this->actingAs($this->superAdministrator())->get(route('platform.audit-log.index'))->assertOk()->getContent();

        $this->assertStringContainsString('<span class="visually-hidden">(current section)</span>', $content);
        $this->assertSame(1, substr_count($content, 'aria-current="page"'), 'Exactly one link is the current page.');
        $this->assertMatchesRegularExpression(
            '~<a class="dropdown-item\s+active\s*"\s+aria-current="page"\s+href="'.preg_quote(route('platform.audit-log.index'), '~').'">Audit Log</a>~',
            $content,
        );
    }

    public function test_entries_are_listed_newest_first_with_the_id_breaking_ties_and_25_per_page(): void
    {
        $superAdministrator = $this->superAdministrator();
        $start = CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC');
        $ids = [];

        foreach (range(1, 25) as $minute) {
            $this->travelTo($start->addMinutes($minute));
            $ids[] = $this->record(AuditAction::LabDataReset, $superAdministrator, null)->id;
        }
        // Two entries recorded at the same moment: the newer ID comes first.
        $this->travelTo($start->addMinutes(30));
        $tieFirst = $this->record(AuditAction::LabDataReset, $superAdministrator, null)->id;
        $tieSecond = $this->record(AuditAction::LabDataReset, $superAdministrator, null)->id;
        $this->travelBack();

        $firstPage = $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))->assertOk()->viewData('entries');
        $secondPage = $this->actingAs($superAdministrator)->get(route('platform.audit-log.index', ['page' => 2]))->assertOk()->viewData('entries');

        $this->assertSame(AuditLogController::PER_PAGE, $firstPage->perPage());
        $this->assertSame(27, $firstPage->total());
        $this->assertSame([$tieSecond, $tieFirst, ...array_slice(array_reverse($ids), 0, 23)], $firstPage->pluck('id')->all());
        $this->assertSame([$ids[1], $ids[0]], $secondPage->pluck('id')->all());
    }

    public function test_the_page_shows_the_time_with_a_machine_readable_datetime(): void
    {
        config(['app.timezone' => 'Asia/Kuala_Lumpur']);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 16:30:05', 'UTC'));
        $superAdministrator = $this->superAdministrator();
        $this->record(AuditAction::LabDataReset, $superAdministrator, null);
        $this->travelBack();

        $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))
            ->assertOk()
            ->assertSee('<time datetime="2026-12-01T16:30:05+00:00">2026-12-02 00:30:05</time>', false);
    }

    public function test_people_are_shown_by_the_name_they_had_when_the_action_was_recorded(): void
    {
        $superAdministrator = $this->superAdministrator('Original Owner Name');
        $student = User::factory()->create(['name' => 'Original Student Name']);
        $this->record(AuditAction::AccountActivated, $superAdministrator, $student, ['target_role' => 'student']);
        $superAdministrator->forceFill(['name' => 'Renamed Owner'])->save();
        $student->forceFill(['name' => 'Renamed Student'])->save();

        $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))
            ->assertOk()
            ->assertSeeInOrder(['Original Owner Name', 'Account activated', 'Original Student Name'])
            ->assertDontSee('Renamed Student');
    }

    public function test_server_command_entries_name_no_actor(): void
    {
        $newSuperAdministrator = $this->superAdministrator('Provisioned Owner');
        $this->record(AuditAction::SuperAdminCreated, null, $newSuperAdministrator, ['initial' => true]);

        $content = $this->actingAs($newSuperAdministrator)->get(route('platform.audit-log.index'))
            ->assertOk()
            ->assertSeeInOrder(['data-audit-entry', 'Server command', 'Super Admin account created', 'Provisioned Owner', 'First Super Admin account:', 'Yes'], false)
            ->getContent();

        $this->assertMatchesRegularExpression('~<td>\s*Server command\s*</td>~', $content, 'The actor cell names the server command.');
        $this->assertStringNotContainsString('Unknown account', $content);
    }

    /**
     * Every action with its details and the fixed text expected in its row.
     *
     * @return array<string, array{AuditAction, bool, bool, array<string, mixed>, list<string>}>
     */
    public static function actions(): array
    {
        return [
            'additional super admin' => [AuditAction::SuperAdminCreated, false, true, ['initial' => false], ['First Super Admin account:', 'No']],
            'account created' => [AuditAction::AccountCreated, true, true, ['role' => 'administrator'], ['Role:', 'Administrator']],
            'account updated' => [AuditAction::AccountUpdated, true, true, ['fields_changed' => ['name', 'email']], ['Fields changed:', 'Name, Email address']],
            'password changed' => [AuditAction::AccountPasswordChanged, true, true, [], ['None']],
            'role changed' => [AuditAction::AccountRoleChanged, true, true, ['from_role' => 'student', 'to_role' => 'administrator'], ['Previous role:', 'Student/Tester', 'New role:', 'Administrator']],
            'activated' => [AuditAction::AccountActivated, true, true, ['target_role' => 'student'], ['Account role:', 'Student/Tester']],
            'deactivated' => [AuditAction::AccountDeactivated, true, true, ['target_role' => 'administrator'], ['Account role:', 'Administrator']],
            'vulnerable mode changed' => [AuditAction::LabVulnerableModeChanged, true, false, ['from' => true, 'to' => false], ['Not applicable', 'Previous setting:', 'Enabled', 'New setting:', 'Disabled']],
            'vulnerable mode recreated' => [AuditAction::LabVulnerableModeChanged, true, false, ['to' => true], ['Not applicable', 'New setting:', 'Enabled']],
            'lab data reset' => [AuditAction::LabDataReset, true, false, [], ['Not applicable', 'None']],
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<string>  $expected
     */
    #[DataProvider('actions')]
    public function test_each_action_is_shown_with_fixed_labels_and_no_stored_values(AuditAction $action, bool $hasActor, bool $hasTarget, array $details, array $expected): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Acting Owner', 'email' => 'acting.owner@example.test']);
        $target = User::factory()->create(['name' => 'Target Person', 'email' => 'target.person@example.test']);
        $this->record($action, $hasActor ? $superAdministrator : null, $hasTarget ? $target : null, $details);

        $response = $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))->assertOk();

        $response->assertSeeInOrder([$action->label(), ...$expected]);
        $content = $response->getContent();
        foreach (['acting.owner@example.test', 'target.person@example.test', $superAdministrator->password, $target->password, $action->value, '{&quot;', '{"', 'from_role', 'fields_changed', 'target_role'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $content);
        }
    }

    public function test_stored_details_outside_the_allowlist_are_never_shown(): void
    {
        $superAdministrator = $this->superAdministrator();
        // A row the application never writes, inserted directly to prove the page ignores it.
        DB::table('audit_logs')->insert([
            'occurred_at' => '2026-12-01 08:00:00+00:00',
            'actor_source' => 'web',
            'actor_user_id' => $superAdministrator->id,
            'actor_name' => 'Platform Owner',
            'action' => 'lab.vulnerable_mode_changed',
            'details' => json_encode(['to' => false, 'from' => 'yes', 'ip' => '203.0.113.9', 'email' => 'leak@example.test', 'sql' => 'SELECT * FROM users']),
        ]);

        $response = $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))->assertOk();

        $response->assertSeeInOrder(['New setting:', 'Disabled'])->assertDontSee('Previous setting:');
        foreach (['203.0.113.9', 'leak@example.test', 'SELECT * FROM users', 'yes'] as $forbidden) {
            $response->assertDontSee($forbidden, false);
        }
    }

    public function test_names_are_escaped(): void
    {
        $superAdministrator = $this->superAdministrator('<script>alert("owner")</script>');
        $target = User::factory()->create(['name' => '<img src=x onerror=alert(1)> & "Eve"']);
        $this->record(AuditAction::AccountPasswordChanged, $superAdministrator, $target);

        $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))
            ->assertOk()
            ->assertSee('&lt;script&gt;alert(&quot;owner&quot;)&lt;/script&gt;', false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt; &amp; &quot;Eve&quot;', false)
            ->assertDontSee('<script>alert', false)
            ->assertDontSee('<img src=x', false);
    }

    public function test_the_page_is_read_only(): void
    {
        $superAdministrator = $this->superAdministrator();
        $entry = $this->record(AuditAction::LabDataReset, $superAdministrator, null);
        $before = (array) DB::table('audit_logs')->sole();

        $content = $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($content, '<form'), 'Only the log-out form is on the page.');

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            foreach ([route('platform.audit-log.index'), url('/platform/audit-log/'.$entry->id)] as $url) {
                $status = $this->actingAs($superAdministrator)->{$method}($url, ['action' => 'account.created'])->getStatusCode();
                $this->assertContains($status, [404, 405], strtoupper($method)." {$url} returned {$status}.");
            }
        }

        $this->assertSame($before, (array) DB::table('audit_logs')->sole());
    }

    public function test_the_audit_log_has_no_route_other_than_the_list(): void
    {
        $auditRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'platform/audit-log'))
            ->map(fn (RoutingRoute $route): array => [$route->getName(), $route->methods()])
            ->values()
            ->all();

        $this->assertSame([['platform.audit-log.index', ['GET', 'HEAD']]], $auditRoutes);
    }

    public function test_listing_entries_does_not_query_per_entry(): void
    {
        $superAdministrator = $this->superAdministrator();
        $student = User::factory()->create();
        $queriesFor = function () use ($superAdministrator): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($superAdministrator)->get(route('platform.audit-log.index'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->record(AuditAction::AccountActivated, $superAdministrator, $student, ['target_role' => 'student']);
        $this->record(AuditAction::LabDataReset, $superAdministrator, null);
        $withTwo = $queriesFor();

        foreach (range(1, 23) as $ignored) {
            $this->record(AuditAction::AccountActivated, $superAdministrator, $student, ['target_role' => 'student']);
        }
        $withTwentyFive = $queriesFor();

        $this->assertSame($withTwo, $withTwentyFive, 'Listing 25 entries must not need more queries than listing 2.');
    }
}
