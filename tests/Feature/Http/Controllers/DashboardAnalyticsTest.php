<?php

namespace Tests\Feature\Http\Controllers;

use App\Demonstrations\ComparisonStatistics;
use App\Enums\DemonstrationType;
use App\Models\ComparisonRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The comparison analytics on the student and administrator dashboards
 * (P5-C): scoping, periods, validation, empty and failure states, chart
 * privacy, accessibility and the dashboard-only Chart.js entry.
 */
class DashboardAnalyticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string NOW = '2026-11-30 12:00:00';

    private const string CHART_ENTRY = 'resources/js/dashboard.js';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse(self::NOW, 'UTC'));
        $this->withoutVite();
    }

    private function student(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    private function administrator(array $attributes = []): User
    {
        return User::factory()->administrator()->create($attributes);
    }

    private function recordAt(User $owner, string $timestamp, int $count = 1): void
    {
        ComparisonRecord::factory()->for($owner)->count($count)->create(['created_at' => CarbonImmutable::parse($timestamp, 'UTC')]);
    }

    /**
     * @return array<string, mixed>
     */
    private function chartJson(TestResponse $response): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="sg-dashboard-chart-data">(.*?)</script>#s', $response->getContent(), $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_student_sees_only_their_own_figures(): void
    {
        $student = $this->student();
        $other = $this->student(['name' => 'Quintessa Otherby', 'email' => 'quintessa.otherby@example.test']);
        ComparisonRecord::factory()->for($student)->normal()->count(2)->create();
        ComparisonRecord::factory()->for($other)->attackPattern()->count(5)->create();

        $response = $this->actingAs($student)->get(route('student.dashboard'))->assertOk();

        $summary = $response->viewData('summary');
        $this->assertSame(2, $summary['total']);
        $this->assertSame(['different' => 0, 'same' => 2, 'not_compared' => 0], $summary['outcomes']);
        $this->assertNull($summary['users']);
        $response->assertSee('Figures for your own comparisons only.')
            ->assertDontSee('Users with comparisons')
            ->assertDontSee('Quintessa Otherby')
            ->assertDontSee('quintessa.otherby@example.test');
    }

    public function test_an_administrator_sees_system_wide_totals_and_distinct_users_including_inactive_accounts(): void
    {
        $administrator = $this->administrator();
        $active = $this->student(['name' => 'Visible Nobody', 'email' => 'visible.nobody@example.test']);
        $inactive = User::factory()->inactive()->create();
        $this->recordAt($active, '2026-11-29 09:00:00', 3);
        $this->recordAt($inactive, '2026-11-20 09:00:00', 2);
        $this->recordAt($administrator, '2026-11-30 08:00:00');
        $this->recordAt($active, '2026-09-01 09:00:00', 4); // outside the default 30 days

        $response = $this->actingAs($administrator)->get(route('admin.dashboard'))->assertOk();

        $this->assertSame(ComparisonStatistics::PERIOD_30_DAYS, $response->viewData('period'), 'The administrator default is 30 days.');
        $response->assertSee('<a class="nav-link active" href="'.e(route('admin.dashboard', ['period' => '30'])).'" aria-current="page">Last 30 days</a>', false);
        $summary = $response->viewData('summary');
        $this->assertSame([6, 3], [$summary['total'], $summary['users']]);
        $response->assertSee('Users with comparisons')
            ->assertSee('including inactive accounts')
            ->assertDontSee('Visible Nobody')
            ->assertDontSee('visible.nobody@example.test');

        $allTime = $this->actingAs($administrator)->get(route('admin.dashboard', ['period' => 'all']))->assertOk()->viewData('summary');
        $this->assertSame([10, 3], [$allTime['total'], $allTime['users']]);
    }

    public function test_the_student_default_period_is_all_time(): void
    {
        $student = $this->student();
        $this->recordAt($student, '2025-03-01 09:00:00');

        $response = $this->actingAs($student)->get(route('student.dashboard'))->assertOk();

        $this->assertSame(ComparisonStatistics::PERIOD_ALL, $response->viewData('period'));
        $this->assertSame(1, $response->viewData('summary')['total']);
        $response->assertSee('<a class="nav-link active" href="'.e(route('student.dashboard', ['period' => 'all'])).'" aria-current="page">All time</a>', false);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dashboardRoutes(): array
    {
        return [
            'student dashboard' => ['student.dashboard'],
            'administrator dashboard' => ['admin.dashboard'],
        ];
    }

    private function viewerFor(string $route): User
    {
        return $route === 'admin.dashboard' ? $this->administrator() : $this->student();
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function invalidQueries(): array
    {
        $cases = [];

        foreach (self::dashboardRoutes() as $label => [$route]) {
            foreach ([
                'unknown period' => ['period' => '90'],
                'leading zero' => ['period' => '07'],
                'decimal' => ['period' => '7.0'],
                'text' => ['period' => 'week'],
                'array' => ['period' => ['7']],
                'user filter' => ['user' => '1'],
                'user filter with a valid period' => ['period' => '7', 'user' => 'someone@example.test'],
            ] as $case => $query) {
                $cases["{$label}: {$case}"] = [$route, $query];
            }
        }

        return $cases;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[DataProvider('invalidQueries')]
    public function test_invalid_periods_and_user_filters_are_rejected(string $route, array $query): void
    {
        $viewer = $this->viewerFor($route);
        ComparisonRecord::factory()->count(2)->create();

        $this->actingAs($viewer)->get(route($route, $query))
            ->assertStatus(422)
            ->assertSee('Invalid dashboard period')
            ->assertDontSee('Comparison analytics')
            ->assertSessionMissing('errors');
    }

    #[DataProvider('dashboardRoutes')]
    public function test_the_empty_states_tell_no_records_apart_from_an_empty_period(string $route): void
    {
        $viewer = $this->viewerFor($route);

        $this->actingAs($viewer)->get(route($route, ['period' => '7']))->assertOk()
            ->assertSee('No comparisons have been recorded yet.')
            ->assertDontSee('No comparisons in the selected period.')
            ->assertDontSee('<canvas', false)
            ->assertDontSee('sg-dashboard-chart-data');

        $this->recordAt($viewer, '2026-01-10 09:00:00');

        $this->actingAs($viewer)->get(route($route, ['period' => '7']))->assertOk()
            ->assertSee('No comparisons in the selected period.')
            ->assertSee(route($route, ['period' => 'all']))
            ->assertDontSee('No comparisons have been recorded yet.')
            ->assertDontSee('<canvas', false);
    }

    #[DataProvider('dashboardRoutes')]
    public function test_a_statistics_failure_shows_a_fixed_notice_and_logs_no_details(string $route): void
    {
        $viewer = $this->viewerFor($route);
        $logged = [];
        Log::setDefaultDriver('null');
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged): void {
            $logged[] = $entry;
        });
        DB::statement('DROP TABLE comparison_records');

        $this->actingAs($viewer)->get(route($route))->assertOk()
            ->assertSee('Summaries are temporarily unavailable.')
            ->assertSee('Comparison analytics')
            ->assertDontSee('comparison_records')
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('<canvas', false);

        $this->assertCount(1, $logged);
        $this->assertSame(ComparisonStatistics::UNAVAILABLE_LOG_MESSAGE, $logged[0]->message);
        $this->assertSame([], $logged[0]->context);
    }

    #[DataProvider('dashboardRoutes')]
    public function test_chart_json_holds_only_fixed_labels_and_counts(string $route): void
    {
        $viewer = $this->viewerFor($route);
        $other = $this->student(['name' => 'Chartless Person', 'email' => 'chartless.person@example.test']);
        ComparisonRecord::factory()->for($viewer)->attackPattern()->count(3)->create();
        ComparisonRecord::factory()->for($other)->failedVulnerable()->create();

        $response = $this->actingAs($viewer)->get(route($route, ['period' => '7']))->assertOk();
        $chart = $this->chartJson($response);

        $allowedLabels = [
            ...array_values(ComparisonStatistics::OUTCOMES),
            ...array_map(fn (DemonstrationType $type): string => $type->demonstration()->title(), DemonstrationType::cases()),
        ];

        array_walk_recursive($chart, function (mixed $leaf) use ($allowedLabels): void {
            if (is_int($leaf)) {
                $this->assertGreaterThanOrEqual(0, $leaf);

                return;
            }

            $this->assertIsString($leaf);
            $this->assertTrue(
                in_array($leaf, $allowedLabels, true) || preg_match('/\A[A-Z][a-z]{2} \d{1,2}\z/', $leaf) === 1,
                "Unexpected chart value: {$leaf}",
            );
        });

        $raw = json_encode($chart);
        foreach (['Chartless Person', 'chartless.person@example.test', $viewer->name, $viewer->email, 'tautology.equal_literals', 'union.select', 'signal.quote', 'SELECT'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }

    #[DataProvider('dashboardRoutes')]
    public function test_each_chart_is_decorative_and_has_an_adjacent_data_table(string $route): void
    {
        $viewer = $this->viewerFor($route);
        ComparisonRecord::factory()->for($viewer)->count(2)->create();

        $response = $this->actingAs($viewer)->get(route($route))->assertOk();

        $this->assertSame(2, substr_count($response->getContent(), '<div class="sg-chart" aria-hidden="true">'));
        $this->assertSame(2, substr_count($response->getContent(), '<canvas'));
        $response->assertSeeInOrder(['id="sg-chart-demonstrations"', '<caption>Outcomes by demonstration'], false)
            ->assertSeeInOrder(['id="sg-chart-activity"', '<caption>Comparisons per day (data for the chart above)</caption>'], false)
            ->assertSee('<h2 class="sg-section-title" id="analytics-heading">Comparison analytics</h2>', false)
            ->assertSee('Different results among compared runs')
            ->assertSee("This table compares the payload classifier's labels with observed result differences only.", false);

        foreach (['attack success', 'success rate', 'misses attacks', 'detection rate'] as $phrase) {
            $this->assertStringNotContainsStringIgnoringCase($phrase, $response->getContent());
        }
    }

    #[DataProvider('dashboardRoutes')]
    public function test_chart_js_loads_only_on_dashboards_with_figures(string $route): void
    {
        $this->withVite();
        $hotFile = tempnam(sys_get_temp_dir(), 'sg-vite-hot');
        file_put_contents($hotFile, 'http://vite.test');
        Vite::useHotFile($hotFile);

        try {
            $viewer = $this->viewerFor($route);

            $this->actingAs($viewer)->get(route($route))->assertOk()->assertDontSee(self::CHART_ENTRY);

            ComparisonRecord::factory()->for($viewer)->create();

            $this->actingAs($viewer)->get(route($route))->assertOk()
                ->assertSee('http://vite.test/'.self::CHART_ENTRY, false)
                ->assertSee('http://vite.test/resources/js/app.js', false);

            foreach (['history.index', 'demonstrations.index'] as $otherPage) {
                $this->actingAs($viewer)->get(route($otherPage))->assertOk()->assertDontSee(self::CHART_ENTRY);
            }
        } finally {
            @unlink($hotFile);
        }

        $appCode = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('js/app.js')));
        $this->assertStringNotContainsString('chart.js', $appCode, 'The shared entry never imports Chart.js.');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function historyConsistencyCases(): array
    {
        return [
            'student, 7 days' => ['student.dashboard', 'history.index', '7'],
            'student, 30 days' => ['student.dashboard', 'history.index', '30'],
            'administrator, 7 days' => ['admin.dashboard', 'admin.history.index', '7'],
            'administrator, 30 days' => ['admin.dashboard', 'admin.history.index', '30'],
            'administrator, all time' => ['admin.dashboard', 'admin.history.index', 'all'],
        ];
    }

    #[DataProvider('historyConsistencyCases')]
    public function test_dashboard_totals_match_the_history_for_the_same_period(string $dashboard, string $history, string $period): void
    {
        $viewer = $this->viewerFor($dashboard);
        $other = $this->student();

        foreach (['2026-11-23 23:59:59', '2026-11-24 00:00:00', '2026-11-30 11:00:00', '2026-10-31 23:59:59', '2026-11-01 00:00:00', '2025-06-01 12:00:00'] as $timestamp) {
            $this->recordAt($viewer, $timestamp);
            $this->recordAt($other, $timestamp, 2);
        }

        $summary = $this->actingAs($viewer)->get(route($dashboard, ['period' => $period]))->assertOk()->viewData('summary');
        $historyUrl = route($history, $summary['from'] === null ? [] : ['from' => $summary['from']]);
        $historyTotal = $this->actingAs($viewer)->get($historyUrl)->assertOk()->viewData('records')->total();

        $this->assertSame($historyTotal, $summary['total']);
        $this->assertGreaterThan(0, $summary['total']);
        $this->actingAs($viewer)->get(route($dashboard, ['period' => $period]))->assertSee($historyUrl);
    }

    #[DataProvider('dashboardRoutes')]
    public function test_a_dashboard_runs_at_most_four_statistics_queries_without_hydrating_records(string $route): void
    {
        $viewer = $this->viewerFor($route);
        ComparisonRecord::factory()->for($viewer)->count(5)->create();
        ComparisonRecord::factory()->count(5)->create();

        $queries = [];
        $hydrated = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'comparison_records')) {
                $queries[] = $query->sql;
            }
        });
        ComparisonRecord::retrieved(function () use (&$hydrated): void {
            $hydrated++;
        });

        $this->actingAs($viewer)->get(route($route))->assertOk();

        $this->assertNotEmpty($queries);
        $this->assertLessThanOrEqual(4, count($queries));
        $this->assertSame(0, $hydrated);
    }

    #[DataProvider('dashboardRoutes')]
    public function test_the_period_navigation_marks_the_current_period(string $route): void
    {
        $viewer = $this->viewerFor($route);

        $response = $this->actingAs($viewer)->get(route($route, ['period' => '7']))->assertOk();

        $response->assertSee('<nav aria-label="Analytics period">', false)
            ->assertSee('<a class="nav-link active" href="'.e(route($route, ['period' => '7'])).'" aria-current="page">Last 7 days</a>', false)
            ->assertSee('<a class="nav-link" href="'.e(route($route, ['period' => '30'])).'">Last 30 days</a>', false);
    }

    public function test_the_dashboards_keep_their_roles_and_offer_no_write_routes(): void
    {
        $student = $this->student();
        $administrator = $this->administrator();

        $this->get(route('student.dashboard'))->assertRedirect(route('login'));
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
        $this->actingAs($student)->get(route('admin.dashboard'))->assertForbidden();
        $this->actingAs($administrator)->get(route('student.dashboard'))->assertForbidden();

        foreach (['student.dashboard' => $student, 'admin.dashboard' => $administrator] as $route => $viewer) {
            $this->actingAs($viewer)->post(route($route))->assertStatus(405);
        }
    }
}
