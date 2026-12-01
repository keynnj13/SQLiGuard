<?php

namespace Tests\Feature\Demonstrations;

use App\Demonstrations\ComparisonStatistics;
use App\Enums\DemonstrationErrorCategory;
use App\Enums\DemonstrationType;
use App\Enums\PayloadCategory;
use App\Models\ComparisonRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Metric definitions, period boundaries and the aggregate-only query design
 * of the dashboard statistics (P5-C), on the in-memory SQLite test database.
 * app.timezone is UTC here; SQLite compares the stored timestamps as text.
 */
class ComparisonStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string NOW = '2026-11-30 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse(self::NOW, 'UTC'));
    }

    private function statistics(): ComparisonStatistics
    {
        return $this->app->make(ComparisonStatistics::class);
    }

    /**
     * Seven records of one student covering every status and outcome:
     * same (2), different (3: attack pattern, failed Vulnerable Mode,
     * truncated) and not compared (2: refused, failed Secure Mode).
     */
    private function seedEveryOutcome(User $student): void
    {
        $factory = ComparisonRecord::factory()->for($student);

        $factory->normal()->count(2)->create(['demonstration_type' => DemonstrationType::Tautology]);
        $factory->attackPattern()->create(['demonstration_type' => DemonstrationType::Tautology, 'classification_category' => PayloadCategory::Tautology]);
        $factory->failedVulnerable(DemonstrationErrorCategory::SyntaxError)->create();
        $factory->refusedVulnerable()->create(['demonstration_type' => DemonstrationType::Comment]);
        $factory->truncatedVulnerable()->create(['demonstration_type' => DemonstrationType::Comment]);
        $factory->failedSecure(DemonstrationErrorCategory::Unexpected)->create(['demonstration_type' => DemonstrationType::Union]);
    }

    public function test_the_metrics_follow_their_definitions_including_failed_refused_and_truncated_states(): void
    {
        $student = User::factory()->create();
        $this->seedEveryOutcome($student);

        $summary = $this->statistics()->summarize(ComparisonRecord::query()->ownedBy($student), ComparisonStatistics::PERIOD_ALL);

        $this->assertSame(7, $summary['total']);
        $this->assertTrue($summary['anyRecords']);
        $this->assertSame(['different' => 3, 'same' => 2, 'not_compared' => 2], $summary['outcomes']);
        $this->assertSame(5, $summary['compared'], 'Compared runs exclude not-compared records.');
        $this->assertSame(60, $summary['differentRate']);
        $this->assertSame(['executed' => 5, 'failed' => 1, 'refused' => 1], $summary['vulnerable']);
        $this->assertSame(['executed' => 6, 'failed' => 1], $summary['secure']);
        $this->assertSame(1, $summary['truncated']);
        $this->assertSame(['label' => 'Syntax error', 'vulnerable' => 1, 'secure' => 0], $summary['errors'][DemonstrationErrorCategory::SyntaxError->value]);
        $this->assertSame(['label' => 'Unexpected', 'vulnerable' => 0, 'secure' => 1], $summary['errors'][DemonstrationErrorCategory::Unexpected->value]);
        $this->assertSame(2, array_sum(array_map(fn (array $error): int => $error['vulnerable'] + $error['secure'], $summary['errors'])));

        $this->assertSame([1, 2, 2, 5], $this->outcomeRow($summary['categories']['normal']));
        $this->assertFalse($summary['categories']['normal']['attackLike']);
        $this->assertTrue($summary['categories']['union']['attackLike']);
        $this->assertSame(1, $summary['categories']['tautology']['different']);
        $this->assertSame(1, $summary['categories']['unknown']['different']);
        $this->assertSame(['different' => 1, 'same' => 0, 'not_compared' => 0, 'total' => 1], $summary['classificationVsOutcome']['attackLike']);
        $this->assertSame(['different' => 2, 'same' => 2, 'not_compared' => 2, 'total' => 6], $summary['classificationVsOutcome']['other']);

        $this->assertSame(['tautology', 'union', 'comment'], array_keys($summary['byDemonstration']));
        $this->assertSame([1, 2, 0, 3], $this->outcomeRow($summary['byDemonstration']['tautology']));
        $this->assertSame([1, 0, 1, 2], $this->outcomeRow($summary['byDemonstration']['union']));
        $this->assertSame([1, 0, 1, 2], $this->outcomeRow($summary['byDemonstration']['comment']));

        $this->assertNull($summary['users'], 'Student summaries never count users.');
        $this->assertTrue($summary['lastComparisonAt']->equalTo(CarbonImmutable::parse(self::NOW)));
    }

    /**
     * @param  array{different: int, same: int, not_compared: int, total: int}  $row
     * @return list<int>
     */
    private function outcomeRow(array $row): array
    {
        return [$row['different'], $row['same'], $row['not_compared'], $row['total']];
    }

    public function test_the_different_results_rate_is_null_when_no_run_was_compared(): void
    {
        $student = User::factory()->create();
        ComparisonRecord::factory()->for($student)->refusedVulnerable()->count(2)->create();
        ComparisonRecord::factory()->for($student)->failedSecure()->create();

        $summary = $this->statistics()->summarize(ComparisonRecord::query(), ComparisonStatistics::PERIOD_ALL);

        $this->assertSame(3, $summary['total']);
        $this->assertSame(0, $summary['compared']);
        $this->assertNull($summary['differentRate']);
        $this->assertSame(3, $summary['outcomes']['not_compared']);
    }

    public function test_the_rate_rounds_to_a_whole_percentage(): void
    {
        ComparisonRecord::factory()->normal()->count(2)->create();
        ComparisonRecord::factory()->attackPattern()->create();

        $this->assertSame(33, $this->statistics()->summarize(ComparisonRecord::query(), ComparisonStatistics::PERIOD_ALL)['differentRate']);
    }

    public function test_the_system_wide_summary_counts_distinct_users_including_inactive_accounts(): void
    {
        $active = User::factory()->create();
        $inactive = User::factory()->inactive()->create();
        $administrator = User::factory()->administrator()->create();
        User::factory()->create(); // no records

        ComparisonRecord::factory()->for($active)->count(3)->create();
        ComparisonRecord::factory()->for($inactive)->count(2)->create();
        ComparisonRecord::factory()->for($administrator)->create();

        $summary = $this->statistics()->summarize(ComparisonRecord::query(), ComparisonStatistics::PERIOD_ALL, countUsers: true);

        $this->assertSame(6, $summary['total']);
        $this->assertSame(3, $summary['users']);
    }

    public function test_an_owned_scope_counts_only_that_users_records(): void
    {
        $student = User::factory()->create();
        ComparisonRecord::factory()->for($student)->count(2)->create();
        ComparisonRecord::factory()->count(5)->create();

        $summary = $this->statistics()->summarize(ComparisonRecord::query()->ownedBy($student), ComparisonStatistics::PERIOD_ALL);

        $this->assertSame(2, $summary['total']);
        $this->assertSame(2, array_sum(array_column($summary['activity'], 'count')));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function periodStarts(): array
    {
        return [
            '7 days: today and the previous 6 days' => [ComparisonStatistics::PERIOD_7_DAYS, '2026-11-24'],
            '30 days: today and the previous 29 days' => [ComparisonStatistics::PERIOD_30_DAYS, '2026-11-01'],
            'all time: no lower boundary' => [ComparisonStatistics::PERIOD_ALL, null],
        ];
    }

    #[DataProvider('periodStarts')]
    public function test_periods_are_calendar_days_including_today(string $period, ?string $start): void
    {
        $this->assertSame($start, ComparisonStatistics::periodStart($period));
    }

    public function test_the_period_start_follows_the_application_timezone(): void
    {
        config(['app.timezone' => 'Asia/Manila']);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 17:30:00', 'UTC')); // 2026-12-01 01:30 in Manila

        $this->assertSame('2026-11-25', ComparisonStatistics::periodStart(ComparisonStatistics::PERIOD_7_DAYS));
    }

    public function test_period_boundaries_include_the_first_day_from_midnight_and_exclude_the_day_before(): void
    {
        $at = fn (string $timestamp) => ComparisonRecord::factory()->create(['created_at' => CarbonImmutable::parse($timestamp, 'UTC')]);

        $at('2026-11-23 23:59:59'); // the day before the 7-day period
        $at('2026-11-24 00:00:00'); // the first second of the 7-day period
        $at('2026-11-30 11:59:59'); // today
        $at('2026-10-31 23:59:59'); // the day before the 30-day period
        $at('2026-11-01 00:00:00'); // the first second of the 30-day period
        $at('2025-01-01 08:00:00'); // long ago

        $summarize = fn (string $period): array => $this->statistics()->summarize(ComparisonRecord::query(), $period);

        $this->assertSame(2, $summarize(ComparisonStatistics::PERIOD_7_DAYS)['total']);
        $this->assertSame(4, $summarize(ComparisonStatistics::PERIOD_30_DAYS)['total']);
        $this->assertSame(6, $summarize(ComparisonStatistics::PERIOD_ALL)['total']);

        $activity = $summarize(ComparisonStatistics::PERIOD_7_DAYS)['activity'];
        $this->assertCount(7, $activity);
        $this->assertSame(['2026-11-24', '2026-11-30'], [$activity[0]['date'], $activity[6]['date']]);
        $this->assertSame([1, 0, 0, 0, 0, 0, 1], array_column($activity, 'count'));
        $this->assertSame('Nov 24', $activity[0]['label']);

        $allTimeActivity = $summarize(ComparisonStatistics::PERIOD_ALL)['activity'];
        $this->assertCount(ComparisonStatistics::ALL_TIME_ACTIVITY_DAYS, $allTimeActivity);
        $this->assertSame('2026-11-01', $allTimeActivity[0]['date']);
        $this->assertSame(4, array_sum(array_column($allTimeActivity, 'count')), 'All-time activity shows only the last 30 days.');
    }

    public function test_an_empty_period_is_told_apart_from_no_records_at_all(): void
    {
        $student = User::factory()->create();
        $scope = fn () => ComparisonRecord::query()->ownedBy($student);

        $none = $this->statistics()->summarize($scope(), ComparisonStatistics::PERIOD_7_DAYS);
        $this->assertSame([0, false], [$none['total'], $none['anyRecords']]);
        $this->assertNull($none['differentRate']);
        $this->assertNull($none['lastComparisonAt']);
        $this->assertSame([0, 0, 0], array_column($none['byDemonstration'], 'total'));
        $this->assertSame(array_fill(0, 7, 0), array_column($none['activity'], 'count'));

        ComparisonRecord::factory()->for($student)->create(['created_at' => CarbonImmutable::parse('2026-01-15 10:00:00', 'UTC')]);

        $older = $this->statistics()->summarize($scope(), ComparisonStatistics::PERIOD_7_DAYS);
        $this->assertSame([0, true], [$older['total'], $older['anyRecords']]);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function querySituations(): array
    {
        return [
            'records in the period' => [ComparisonStatistics::PERIOD_30_DAYS, true],
            'empty period' => [ComparisonStatistics::PERIOD_7_DAYS, false],
            'all time' => [ComparisonStatistics::PERIOD_ALL, true],
        ];
    }

    #[DataProvider('querySituations')]
    public function test_at_most_four_aggregate_queries_run_and_no_record_is_hydrated(string $period, bool $recent): void
    {
        ComparisonRecord::factory()->count(6)->create(['created_at' => $recent ? now() : CarbonImmutable::parse('2026-01-15 10:00:00', 'UTC')]);

        $queries = [];
        $hydrated = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        ComparisonRecord::retrieved(function () use (&$hydrated): void {
            $hydrated++;
        });

        $this->statistics()->summarize(ComparisonRecord::query(), $period, countUsers: true);

        $this->assertLessThanOrEqual(4, count($queries));
        $this->assertSame(0, $hydrated, 'No comparison record may be loaded for statistics.');

        foreach ($queries as $sql) {
            $this->assertStringContainsString('comparison_records', $sql);
            $this->assertDoesNotMatchRegularExpression('/\Aselect \* from/i', $sql, 'No query selects whole records.');
            $this->assertMatchesRegularExpression('/\b(count|sum|max)\(|\bexists\b/i', $sql, 'Every statistics query is an aggregate.');
        }
    }

    public function test_chart_data_contains_only_fixed_labels_and_counts(): void
    {
        ComparisonRecord::factory()->attackPattern()->count(3)->create();

        $chart = ComparisonStatistics::chartData($this->statistics()->summarize(ComparisonRecord::query(), ComparisonStatistics::PERIOD_7_DAYS));

        $this->assertSame(['outcomeLabels', 'byDemonstration', 'activity'], array_keys($chart));
        $this->assertSame(['Different results', 'Same results', 'Not compared'], $chart['outcomeLabels']);
        $this->assertSame(array_map(fn (DemonstrationType $type): string => $type->demonstration()->title(), DemonstrationType::cases()), $chart['byDemonstration']['labels']);
        $this->assertSame(3, array_sum($chart['byDemonstration']['different']));
        $this->assertSame(3, array_sum($chart['activity']['counts']));

        array_walk_recursive($chart, function (mixed $leaf): void {
            $this->assertTrue(is_int($leaf) || is_string($leaf));
        });
    }

    public function test_a_database_failure_returns_null_and_logs_one_fixed_message(): void
    {
        DB::statement('DROP TABLE comparison_records');

        $logged = [];
        Log::setDefaultDriver('null');
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged): void {
            $logged[] = $entry;
        });

        $this->assertNull($this->statistics()->summarizeOrNull(ComparisonRecord::query(), ComparisonStatistics::PERIOD_ALL));

        $this->assertCount(1, $logged);
        $this->assertSame('warning', $logged[0]->level);
        $this->assertSame(ComparisonStatistics::UNAVAILABLE_LOG_MESSAGE, $logged[0]->message);
        $this->assertSame([], $logged[0]->context);
    }
}
