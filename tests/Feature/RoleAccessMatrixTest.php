<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\DemonstrationType;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\ComparisonRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The approved access matrix for the three roles and guests, checked through
 * the real routes (route middleware, policies and gates together), and a
 * check that no page shows a signed-in user a link they would be refused.
 */
class RoleAccessMatrixTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const int GUEST = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * Each page with the status each actor receives, in the order
     * [Super Admin, Administrator, Student, guest]. 302 for a guest is the
     * redirect to the login page.
     *
     * @return array<string, array{string, array{int, int, int, int}}>
     */
    public static function matrix(): array
    {
        return [
            'super admin dashboard' => ['platform.dashboard', [200, 403, 403, 302]],
            'administrator dashboard' => ['admin.dashboard', [403, 200, 403, 302]],
            'student dashboard' => ['student.dashboard', [403, 403, 200, 302]],
            'accounts' => ['admin.users.index', [200, 200, 403, 302]],
            'all history' => ['admin.history.index', [200, 200, 403, 302]],
            "another user's record" => ['history.show', [200, 200, 404, 302]],
            'personal history' => ['history.index', [403, 200, 200, 302]],
            'lab controls' => ['admin.lab-controls.show', [200, 200, 403, 302]],
            'audit log' => ['platform.audit-log.index', [200, 403, 403, 302]],
            'demonstration list' => ['demonstrations.index', [403, 200, 200, 302]],
            'demonstration page' => ['demonstrations.show', [403, 200, 200, 302]],
        ];
    }

    /**
     * @param  array{int, int, int, int}  $statuses
     */
    #[DataProvider('matrix')]
    public function test_each_actor_receives_the_approved_response(string $routeName, array $statuses): void
    {
        $owner = User::factory()->create();
        $parameters = match ($routeName) {
            'history.show' => ['comparisonRecord' => ComparisonRecord::factory()->for($owner)->create()],
            'demonstrations.show' => ['demonstration' => DemonstrationType::Union],
            default => [],
        };
        $actors = [
            User::factory()->superAdministrator()->create(),
            User::factory()->administrator()->create(),
            User::factory()->create(),
            self::GUEST,
        ];

        foreach ($actors as $index => $actor) {
            $this->app['auth']->forgetGuards();
            if ($actor instanceof User) {
                $this->actingAs($actor);
            }

            $response = $this->get(route($routeName, $parameters));

            $this->assertSame($statuses[$index], $response->getStatusCode(), "Actor #{$index} on {$routeName}.");
            if ($actor === self::GUEST) {
                $response->assertRedirect(route('login'));
            }
        }
    }

    public function test_a_student_opens_their_own_record(): void
    {
        $student = User::factory()->create();
        $record = ComparisonRecord::factory()->for($student)->create();

        $this->actingAs($student)->get(route('history.show', $record))->assertOk();
    }

    /**
     * The pages each role can open, to be checked for links.
     *
     * @return array<string, array{Role, list<string>}>
     */
    public static function pagesByRole(): array
    {
        return [
            'super admin' => [Role::SuperAdministrator, [
                'platform.dashboard', 'platform.audit-log.index', 'admin.users.index', 'admin.users.create',
                'admin.users.edit', 'admin.history.index', 'history.show', 'admin.lab-controls.show', 'home',
            ]],
            'administrator' => [Role::Administrator, [
                'admin.dashboard', 'admin.users.index', 'admin.history.index', 'history.index', 'history.show',
                'admin.lab-controls.show', 'demonstrations.index', 'home',
            ]],
            'student' => [Role::Student, [
                'student.dashboard', 'history.index', 'history.show', 'demonstrations.index', 'home',
            ]],
        ];
    }

    /**
     * @param  list<string>  $routeNames
     */
    #[DataProvider('pagesByRole')]
    public function test_no_page_links_to_a_page_its_viewer_is_refused(Role $role, array $routeNames): void
    {
        $viewer = User::factory()->create(['role' => $role]);
        $student = User::factory()->create();
        $ownRecord = ComparisonRecord::factory()->for($viewer)->normal()->create(['demonstration_type' => DemonstrationType::Tautology]);
        $othersRecord = ComparisonRecord::factory()->for($student)->attackPattern()->create();
        // Enough audit entries for a second page, so pagination links are checked too.
        foreach (range(1, 26) as $ignored) {
            DB::transaction(fn (): AuditLog => AuditLog::record(AuditAction::AccountActivated, $viewer, $student, ['target_role' => 'student']));
        }

        $checked = [];
        foreach ($routeNames as $routeName) {
            $parameters = match ($routeName) {
                'admin.users.edit' => ['user' => $student],
                'history.show' => ['comparisonRecord' => $role === Role::Student ? $ownRecord : $othersRecord],
                default => [],
            };
            $content = $this->actingAs($viewer)->get(route($routeName, $parameters))->assertOk()->getContent();

            foreach ($this->internalLinks($content) as $url) {
                if (isset($checked[$url])) {
                    continue;
                }
                $checked[$url] = true;
                $status = $this->actingAs($viewer)->get($url)->getStatusCode();
                $this->assertLessThan(400, $status, "{$routeName} links to {$url}, which returned {$status} for a {$role->value}.");
            }
        }

        $this->assertNotEmpty($checked);
    }

    /**
     * The application URLs linked from a page (no fragments, assets or other hosts).
     *
     * @return list<string>
     */
    private function internalLinks(string $content): array
    {
        preg_match_all('/href="([^"]+)"/', $content, $matches);
        $base = rtrim(url('/'), '/');

        return array_values(array_unique(array_filter(
            array_map(fn (string $href): string => html_entity_decode($href, ENT_QUOTES), $matches[1]),
            fn (string $url): bool => str_starts_with($url, $base)
                && preg_match('/\.(png|svg|ico|css|js)(\?|$)/', $url) !== 1,
        )));
    }
}
