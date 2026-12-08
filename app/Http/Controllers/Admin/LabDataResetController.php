<?php

namespace App\Http\Controllers\Admin;

use App\Demonstrations\LabDemoDataResetter;
use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResetLabDataRequest;
use App\Models\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reset of the fictitious lab demonstration data (Lab Controls), by a Super
 * Admin or an Administrator. The route is in the
 * `role:super_administrator,administrator` group with CSRF and
 * `throttle:lab-data-reset`; ResetLabDataRequest authorizes against
 * LabControlSettingPolicy::resetLabData and checks the typed confirmation.
 *
 * All lab data work is done by LabDemoDataResetter, the same code the
 * seeder uses. Logs carry fixed messages and the administrator ID only:
 * never the confirmation, lab records, digests, SQL or exception details.
 *
 * The reset and its audit entry (lab.data_reset) run in one outer
 * transaction on the default connection, which is the resetter's `pgsql`
 * connection in every environment that uses PostgreSQL; the resetter's own
 * transaction becomes a savepoint inside it. If either the reset or the
 * audit entry fails, both are rolled back and the fixed failure message is
 * shown, so a failed reset never leaves a success entry.
 */
class LabDataResetController extends Controller
{
    public const string SUCCESS_MESSAGE = 'The lab demonstration data was reset to its original sample records.';

    public const string FAILURE_MESSAGE = 'The lab demonstration data could not be reset. No changes were saved.';

    /**
     * Handle the incoming request.
     */
    public function __invoke(ResetLabDataRequest $request, LabDemoDataResetter $resetter): RedirectResponse
    {
        $administrator = $request->user();
        $administratorId = $administrator->getKey();

        try {
            DB::transaction(function () use ($resetter, $administrator): void {
                $resetter->reset();
                AuditLog::record(AuditAction::LabDataReset, $administrator, null);
            });
        } catch (Throwable) {
            // Deliberately not reported: a database exception would carry SQL and bindings.
            Log::warning('The lab demonstration data could not be reset.', ['administrator_id' => $administratorId]);

            return redirect()->route('admin.lab-controls.show')
                ->withErrors(['lab_data_reset' => self::FAILURE_MESSAGE]);
        }

        Log::info('Lab demonstration data reset.', ['administrator_id' => $administratorId]);

        return redirect()->route('admin.lab-controls.show')->with('status', self::SUCCESS_MESSAGE);
    }
}
