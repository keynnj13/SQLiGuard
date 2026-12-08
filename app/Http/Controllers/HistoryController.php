<?php

namespace App\Http\Controllers;

use App\Http\Requests\ComparisonHistoryRequest;
use App\Models\ComparisonRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Personal demonstration history and the record detail page.
 *
 * The list (`role:administrator,student`) always contains only the signed-in
 * user's own records, also for administrators; everyone's history is
 * Admin\HistoryController. The detail page is also open to Super Admins
 * (`role:super_administrator,administrator,student`), since All History links
 * to it. Records are read-only and contain metadata only.
 */
class HistoryController extends Controller
{
    /**
     * List the signed-in user's own comparisons, newest first.
     */
    public function index(ComparisonHistoryRequest $request): View
    {
        Gate::authorize('viewAny', ComparisonRecord::class);

        $filters = $request->filters();

        return view('history.index', [
            'records' => ComparisonRecord::query()
                ->ownedBy($request->user())
                ->filtered($filters)
                ->newestFirst()
                ->paginate(15)
                ->withQueryString(),
            'filters' => $filters,
        ]);
    }

    /**
     * Show one comparison: Super Admins and Administrators any record, others
     * only their own (404 otherwise).
     *
     * Viewers who may see everyone's history are shown the record's owner by
     * name and account status only, never their email address.
     */
    public function show(Request $request, ComparisonRecord $comparisonRecord): View
    {
        Gate::authorize('view', $comparisonRecord);

        $showOwner = $request->user()->can('viewAll', ComparisonRecord::class);

        if ($showOwner) {
            $comparisonRecord->load('user:id,name,is_active');
        }

        $classification = $comparisonRecord->storedClassification();
        $fieldLabels = array_map(fn (array $field): string => $field['label'], $comparisonRecord->demonstration_type->demonstration()->fields());

        return view('history.show', [
            'record' => $comparisonRecord,
            'classification' => $classification,
            'classificationRules' => $classification->displayRules($fieldLabels),
            'showOwner' => $showOwner,
        ]);
    }
}
