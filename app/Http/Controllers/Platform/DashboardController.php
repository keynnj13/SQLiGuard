<?php

namespace App\Http\Controllers\Platform;

use App\Demonstrations\ComparisonStatistics;
use App\Demonstrations\VulnerableMode;
use App\Http\Controllers\Controller;
use App\Http\Requests\DashboardPeriodRequest;
use App\Models\AuditLog;
use App\Models\ComparisonRecord;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The Super Admin dashboard (`/platform/dashboard`, `role:super_administrator`),
 * the Super Admin's landing page. Read-only: it shows system-wide comparison
 * analytics (the administrator dashboard's figures), account counts per role,
 * the most recent audit entries and the Vulnerable Mode state, and links to
 * the pages where changes are made.
 */
class DashboardController extends Controller
{
    public const int RECENT_ACTIVITY_LIMIT = 10;

    public function __invoke(DashboardPeriodRequest $request, ComparisonStatistics $statistics): View
    {
        Gate::authorize('viewAll', ComparisonRecord::class);
        Gate::authorize('viewAny', AuditLog::class);

        $period = $request->period(default: ComparisonStatistics::PERIOD_30_DAYS);

        return view('platform.dashboard', [
            'period' => $period,
            'summary' => $statistics->summarizeOrNull(ComparisonRecord::query(), $period, countUsers: true),
            'accountCounts' => User::countsByRoleAndStatus(),
            'recentActivity' => AuditLog::query()->newestFirst()->limit(self::RECENT_ACTIVITY_LIMIT)->get(),
            'vulnerableModeState' => VulnerableMode::state(),
        ]);
    }
}
