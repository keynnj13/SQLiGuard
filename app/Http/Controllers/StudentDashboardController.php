<?php

namespace App\Http\Controllers;

use App\Demonstrations\ComparisonStatistics;
use App\Http\Requests\DashboardPeriodRequest;
use App\Models\ComparisonRecord;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The Student/Tester dashboard (`/student/dashboard`): workspace links and
 * aggregate figures over the student's own comparison records only.
 */
class StudentDashboardController extends Controller
{
    public function __invoke(DashboardPeriodRequest $request, ComparisonStatistics $statistics): View
    {
        Gate::authorize('viewAny', ComparisonRecord::class);

        $period = $request->period(default: ComparisonStatistics::PERIOD_ALL);

        return view('student.dashboard', [
            'period' => $period,
            'summary' => $statistics->summarizeOrNull(
                ComparisonRecord::query()->ownedBy($request->user()),
                $period,
            ),
        ]);
    }
}
