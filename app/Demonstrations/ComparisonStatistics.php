<?php

namespace App\Demonstrations;

use App\Enums\DemonstrationErrorCategory;
use App\Enums\DemonstrationType;
use App\Enums\PayloadCategory;
use App\Models\ComparisonRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * Dashboard analytics (P5-C): aggregate figures over the comparison history
 * (`public.comparison_records`, application connection).
 *
 * The caller passes the scope: `ComparisonRecord::query()->ownedBy($user)`
 * for a student, or the unscoped query for administrators (system-wide,
 * including inactive accounts). Every figure is computed by the database with
 * aggregate queries: no comparison record is loaded or hydrated, and at most
 * four queries run per dashboard (summary, per demonstration, activity, and
 * an existence check only when the period is empty). Only stored metadata is
 * counted; nothing here reads input, SQL, bindings or rows, which are never
 * stored. Durations are deliberately not summarized: they are not a
 * performance benchmark (docs/architecture.md section 10.2).
 *
 * Periods are whole calendar days in `app.timezone`, including today, with
 * the same boundaries as the history `from` filter (ComparisonRecord::filtered()).
 */
final class ComparisonStatistics
{
    public const string PERIOD_7_DAYS = '7';

    public const string PERIOD_30_DAYS = '30';

    public const string PERIOD_ALL = 'all';

    /**
     * Period value => label, in display order.
     *
     * @var array<string, string>
     */
    public const array PERIODS = [
        self::PERIOD_7_DAYS => 'Last 7 days',
        self::PERIOD_30_DAYS => 'Last 30 days',
        self::PERIOD_ALL => 'All time',
    ];

    /**
     * Days shown by the activity chart for "All time".
     */
    public const int ALL_TIME_ACTIVITY_DAYS = 30;

    /**
     * Outcome key => label, the same wording as the history pages.
     *
     * @var array<string, string>
     */
    public const array OUTCOMES = [
        'different' => 'Different results',
        'same' => 'Same results',
        'not_compared' => 'Not compared',
    ];

    public const string UNAVAILABLE_LOG_MESSAGE = 'Dashboard statistics could not be loaded.';

    /**
     * SQL condition for each outcome (results_differ, section 10.2).
     *
     * @var array<string, string>
     */
    private const array OUTCOME_CONDITIONS = [
        'different' => 'results_differ IS TRUE',
        'same' => 'results_differ IS FALSE',
        'not_compared' => 'results_differ IS NULL',
    ];

    /**
     * The first calendar day of the period (Y-m-d in app.timezone), or null for all time.
     */
    public static function periodStart(string $period): ?string
    {
        return match ($period) {
            self::PERIOD_7_DAYS => self::today()->subDays(6)->format('Y-m-d'),
            self::PERIOD_30_DAYS => self::today()->subDays(29)->format('Y-m-d'),
            default => null,
        };
    }

    /**
     * Summarize, or return null after logging one fixed warning when the
     * database cannot answer. The exception, SQL and bindings are not logged.
     *
     * @param  Builder<ComparisonRecord>  $scope
     * @return array<string, mixed>|null
     */
    public function summarizeOrNull(Builder $scope, string $period, bool $countUsers = false): ?array
    {
        try {
            return $this->summarize($scope, $period, $countUsers);
        } catch (PDOException) {
            Log::warning(self::UNAVAILABLE_LOG_MESSAGE);

            return null;
        }
    }

    /**
     * @param  Builder<ComparisonRecord>  $scope  the records the viewer may see
     * @return array{
     *     period: string,
     *     periodLabel: string,
     *     from: string|null,
     *     total: int,
     *     anyRecords: bool,
     *     outcomes: array<string, int>,
     *     compared: int,
     *     differentRate: int|null,
     *     vulnerable: array{executed: int, failed: int, refused: int},
     *     secure: array{executed: int, failed: int},
     *     truncated: int,
     *     errors: array<string, array{label: string, vulnerable: int, secure: int}>,
     *     categories: array<string, array{label: string, attackLike: bool, different: int, same: int, not_compared: int, total: int}>,
     *     classificationVsOutcome: array{attackLike: array<string, int>, other: array<string, int>},
     *     byDemonstration: array<string, array{label: string, different: int, same: int, not_compared: int, total: int}>,
     *     activity: list<array{date: string, label: string, count: int}>,
     *     lastComparisonAt: CarbonImmutable|null,
     *     users: int|null
     * }
     */
    public function summarize(Builder $scope, string $period, bool $countUsers = false): array
    {
        $from = self::periodStart($period);
        $periodScope = (clone $scope)->filtered($from === null ? [] : ['from' => $from]);

        $summary = $this->summaryRow($periodScope, $countUsers);
        $total = (int) $summary->total;
        $anyRecords = $total > 0 || ($from !== null && (clone $scope)->toBase()->exists());

        $outcomes = array_map(fn (string $key): int => (int) $summary->{"outcome_{$key}"}, array_combine(array_keys(self::OUTCOMES), array_keys(self::OUTCOMES)));
        $compared = $outcomes['different'] + $outcomes['same'];

        return [
            'period' => $period,
            'periodLabel' => self::PERIODS[$period],
            'from' => $from,
            'total' => $total,
            'anyRecords' => $anyRecords,
            'outcomes' => $outcomes,
            'compared' => $compared,
            'differentRate' => $compared === 0 ? null : (int) round($outcomes['different'] * 100 / $compared),
            'vulnerable' => [
                'executed' => (int) $summary->vulnerable_executed,
                'failed' => (int) $summary->vulnerable_failed,
                'refused' => (int) $summary->vulnerable_refused,
            ],
            'secure' => [
                'executed' => (int) $summary->secure_executed,
                'failed' => (int) $summary->secure_failed,
            ],
            'truncated' => (int) $summary->vulnerable_truncated,
            'errors' => $this->errors($summary),
            ...$this->classification($summary),
            'byDemonstration' => $total === 0 ? $this->emptyByDemonstration() : $this->byDemonstration($periodScope),
            'activity' => $total === 0 ? $this->activityDays($period) : $this->activity($scope, $period),
            'lastComparisonAt' => $summary->last_created_at === null
                ? null
                : CarbonImmutable::parse($summary->last_created_at)->setTimezone(config('app.timezone')),
            'users' => $countUsers ? (int) $summary->users : null,
        ];
    }

    /**
     * Chart data for resources/js/dashboard.js: fixed labels and counts only.
     * Never names, emails, input, SQL, bindings or rows.
     *
     * @param  array<string, mixed>  $summary  the result of summarize()
     * @return array{outcomeLabels: list<string>, byDemonstration: array{labels: list<string>, different: list<int>, same: list<int>, notCompared: list<int>}, activity: array{labels: list<string>, counts: list<int>}}
     */
    public static function chartData(array $summary): array
    {
        $byDemonstration = array_values($summary['byDemonstration']);

        return [
            'outcomeLabels' => array_values(self::OUTCOMES),
            'byDemonstration' => [
                'labels' => array_column($byDemonstration, 'label'),
                'different' => array_column($byDemonstration, 'different'),
                'same' => array_column($byDemonstration, 'same'),
                'notCompared' => array_column($byDemonstration, 'not_compared'),
            ],
            'activity' => [
                'labels' => array_column($summary['activity'], 'label'),
                'counts' => array_column($summary['activity'], 'count'),
            ],
        ];
    }

    /**
     * Query 1: every single-row figure for the period.
     *
     * @param  Builder<ComparisonRecord>  $periodScope
     */
    private function summaryRow(Builder $periodScope, bool $countUsers): object
    {
        $columns = ['COUNT(*) AS total', 'MAX(created_at) AS last_created_at'];
        $bindings = [];
        $sum = function (string $alias, string $condition, array $conditionBindings = []) use (&$columns, &$bindings): void {
            $columns[] = "SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END) AS {$alias}";
            array_push($bindings, ...$conditionBindings);
        };

        foreach (self::OUTCOME_CONDITIONS as $key => $condition) {
            $sum("outcome_{$key}", $condition);
        }

        foreach ([ModeResult::EXECUTED, ModeResult::FAILED, ModeResult::REFUSED] as $status) {
            $sum("vulnerable_{$status}", 'vulnerable_status = ?', [$status]);
        }

        foreach ([ModeResult::EXECUTED, ModeResult::FAILED] as $status) {
            $sum("secure_{$status}", 'secure_status = ?', [$status]);
        }

        $sum('vulnerable_truncated', 'vulnerable_truncated IS TRUE');

        foreach (DemonstrationErrorCategory::cases() as $category) {
            $sum("vulnerable_error_{$category->value}", 'vulnerable_error_category = ?', [$category->value]);
            $sum("secure_error_{$category->value}", 'secure_error_category = ?', [$category->value]);
        }

        foreach (PayloadCategory::cases() as $category) {
            foreach (self::OUTCOME_CONDITIONS as $key => $condition) {
                $sum("category_{$category->value}_{$key}", "classification_category = ? AND {$condition}", [$category->value]);
            }
        }

        if ($countUsers) {
            $columns[] = 'COUNT(DISTINCT user_id) AS users';
        }

        return (clone $periodScope)->toBase()->selectRaw(implode(', ', $columns), $bindings)->first();
    }

    /**
     * Failures per error category and mode, from the summary row.
     *
     * @return array<string, array{label: string, vulnerable: int, secure: int}>
     */
    private function errors(object $summary): array
    {
        $errors = [];

        foreach (DemonstrationErrorCategory::cases() as $category) {
            $errors[$category->value] = [
                'label' => ucfirst(str_replace('_', ' ', $category->value)),
                'vulnerable' => (int) $summary->{"vulnerable_error_{$category->value}"},
                'secure' => (int) $summary->{"secure_error_{$category->value}"},
            ];
        }

        return $errors;
    }

    /**
     * Classification categories (M10) and the neutral label-versus-outcome
     * cross-tabulation (M11). "Attack-like" means the classifier's label is
     * one of PayloadCategory::PRECEDENCE, as Classification::isAttackPattern().
     *
     * @return array{categories: array<string, array{label: string, attackLike: bool, different: int, same: int, not_compared: int, total: int}>, classificationVsOutcome: array{attackLike: array<string, int>, other: array<string, int>}}
     */
    private function classification(object $summary): array
    {
        $categories = [];
        $crossTab = ['attackLike' => [], 'other' => []];

        foreach (['attackLike', 'other'] as $group) {
            $crossTab[$group] = array_fill_keys([...array_keys(self::OUTCOMES), 'total'], 0);
        }

        foreach (PayloadCategory::cases() as $category) {
            $attackLike = in_array($category, PayloadCategory::PRECEDENCE, true);
            $row = ['label' => $category->label(), 'attackLike' => $attackLike, 'total' => 0];

            foreach (array_keys(self::OUTCOMES) as $key) {
                $row[$key] = (int) $summary->{"category_{$category->value}_{$key}"};
                $row['total'] += $row[$key];
                $crossTab[$attackLike ? 'attackLike' : 'other'][$key] += $row[$key];
            }

            $crossTab[$attackLike ? 'attackLike' : 'other']['total'] += $row['total'];
            $categories[$category->value] = $row;
        }

        return ['categories' => $categories, 'classificationVsOutcome' => $crossTab];
    }

    /**
     * Query 2: outcomes per demonstration type (at most three rows).
     *
     * @param  Builder<ComparisonRecord>  $periodScope
     * @return array<string, array{label: string, different: int, same: int, not_compared: int, total: int}>
     */
    private function byDemonstration(Builder $periodScope): array
    {
        $columns = ['demonstration_type', 'COUNT(*) AS total'];

        foreach (self::OUTCOME_CONDITIONS as $key => $condition) {
            $columns[] = "SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END) AS {$key}";
        }

        $rows = (clone $periodScope)->toBase()
            ->selectRaw(implode(', ', $columns))
            ->groupBy('demonstration_type')
            ->get()
            ->keyBy('demonstration_type');

        $result = $this->emptyByDemonstration();

        foreach ($result as $type => $entry) {
            $row = $rows->get($type);

            if ($row === null) {
                continue;
            }

            $result[$type] = ['label' => $entry['label'], 'total' => (int) $row->total]
                + array_map(fn (string $key): int => (int) $row->{$key}, array_combine(array_keys(self::OUTCOMES), array_keys(self::OUTCOMES)));
        }

        return $result;
    }

    /**
     * Every demonstration type with zero counts, in enum order.
     *
     * @return array<string, array{label: string, different: int, same: int, not_compared: int, total: int}>
     */
    private function emptyByDemonstration(): array
    {
        $result = [];

        foreach (DemonstrationType::cases() as $type) {
            $result[$type->value] = ['label' => $type->demonstration()->title(), 'different' => 0, 'same' => 0, 'not_compared' => 0, 'total' => 0];
        }

        return $result;
    }

    /**
     * Query 3: comparisons per calendar day across the activity window
     * (the period, or the last 30 days for "All time"), one conditional count
     * per day with the same timezone-aware boundaries as the history filter.
     *
     * @param  Builder<ComparisonRecord>  $scope
     * @return list<array{date: string, label: string, count: int}>
     */
    private function activity(Builder $scope, string $period): array
    {
        $days = $this->activityDays($period);
        $columns = [];
        $bindings = [];

        foreach ($days as $index => $day) {
            $columns[] = "SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS day_{$index}";
            array_push($bindings, self::boundary($day['date']), self::boundary($day['date'], nextDay: true));
        }

        $row = (clone $scope)->toBase()
            ->selectRaw(implode(', ', $columns), $bindings)
            ->where('created_at', '>=', self::boundary($days[0]['date']))
            ->first();

        foreach ($days as $index => $day) {
            $days[$index]['count'] = (int) $row->{"day_{$index}"};
        }

        return $days;
    }

    /**
     * The calendar days of the activity window, oldest first, with zero counts.
     *
     * @return list<array{date: string, label: string, count: int}>
     */
    private function activityDays(string $period): array
    {
        $length = $period === self::PERIOD_7_DAYS ? 7 : ($period === self::PERIOD_30_DAYS ? 30 : self::ALL_TIME_ACTIVITY_DAYS);
        $first = self::today()->subDays($length - 1);
        $days = [];

        for ($offset = 0; $offset < $length; $offset++) {
            $day = $first->addDays($offset);
            $days[] = ['date' => $day->format('Y-m-d'), 'label' => $day->format('M j'), 'count' => 0];
        }

        return $days;
    }

    /**
     * Start of a calendar day (or of the next one) in app.timezone, bound in
     * UTC with its offset, exactly as ComparisonRecord::filtered() does.
     */
    private static function boundary(string $date, bool $nextDay = false): string
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $date, config('app.timezone'));

        return ($nextDay ? $start->addDay() : $start)->utc()->format('Y-m-d H:i:sP');
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }
}
