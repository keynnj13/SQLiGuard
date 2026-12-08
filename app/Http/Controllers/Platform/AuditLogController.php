<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The read-only audit log (`/platform/audit-log`, `role:super_administrator`).
 *
 * There is no other action: entries are written only by AuditLog::record()
 * inside the change they record, and are never edited, deleted or exported
 * here. People are shown by the name snapshot stored in each entry, so no
 * account is loaded and no email address is shown.
 */
class AuditLogController extends Controller
{
    public const int PER_PAGE = 25;

    /**
     * List the audit entries, newest first.
     */
    public function index(): View
    {
        Gate::authorize('viewAny', AuditLog::class);

        return view('platform.audit-log.index', [
            'entries' => AuditLog::query()->newestFirst()->paginate(self::PER_PAGE),
        ]);
    }
}
