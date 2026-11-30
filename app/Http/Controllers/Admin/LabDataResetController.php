<?php

namespace App\Http\Controllers\Admin;

use App\Demonstrations\LabDemoDataResetter;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResetLabDataRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Administrator reset of the fictitious lab demonstration data (Lab
 * Controls). The route is in the `role:administrator` group with CSRF and
 * `throttle:lab-data-reset`; ResetLabDataRequest authorizes against
 * LabControlSettingPolicy::resetLabData and checks the typed confirmation.
 *
 * All database work is done by LabDemoDataResetter, the same code the
 * seeder uses. Logs carry fixed messages and the administrator ID only:
 * never the confirmation, lab records, digests, SQL or exception details.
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
        $administratorId = $request->user()->getKey();

        try {
            $resetter->reset();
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
