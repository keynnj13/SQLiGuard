<?php

namespace App\Http\Controllers\Admin;

use App\Demonstrations\ComparisonStatistics;
use App\Http\Controllers\Controller;
use App\Http\Requests\DashboardPeriodRequest;
use App\Models\ComparisonRecord;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The administrator dashboard (`/admin/dashboard`): administration links and
 * system-wide aggregate figures over every user's comparison records,
 * including inactive accounts. There are no per-user summaries.
 */
class DashboardController extends Controller
{
    public function __invoke(DashboardPeriodRequest $request, ComparisonStatistics $statistics): View
    {
        Gate::authorize('viewAll', ComparisonRecord::class);

        $period = $request->period(default: ComparisonStatistics::PERIOD_30_DAYS);

        return view('admin.dashboard', [
            'period' => $period,
            'summary' => $statistics->summarizeOrNull(ComparisonRecord::query(), $period, countUsers: true),
        ]);
    }
}
