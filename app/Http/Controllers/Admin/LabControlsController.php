<?php

namespace App\Http\Controllers\Admin;

use App\Demonstrations\VulnerableMode;
use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateVulnerableModeRequest;
use App\Models\AuditLog;
use App\Models\LabControlSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;
use Throwable;

/**
 * Lab Controls for Super Admins and Administrators. Routes are in the
 * `role:super_administrator,administrator` group; every action is also
 * authorized against LabControlSettingPolicy.
 *
 * The Vulnerable Mode setting can only make Vulnerable Mode stricter: it is
 * never consulted outside the local environment (VulnerableMode). Secure
 * Mode never depends on it.
 */
class LabControlsController extends Controller
{
    /**
     * Show the configured setting and the effective availability.
     */
    public function show(): View
    {
        Gate::authorize('view', LabControlSetting::class);

        $setting = null;
        $settingReadable = true;

        try {
            $setting = LabControlSetting::query()
                ->with('updatedBy:id,name,email')
                ->find(LabControlSetting::SINGLETON_ID);
        } catch (Throwable) {
            $settingReadable = false;
            Log::warning('The Vulnerable Mode setting could not be read for Lab Controls.');
        }

        return view('admin.lab-controls.show', [
            'setting' => $setting,
            'settingReadable' => $settingReadable,
            'isLocal' => app()->environment('local'),
            'availability' => VulnerableMode::state(),
        ]);
    }

    /**
     * Enable or disable Vulnerable Mode. The acting administrator is taken
     * from the authenticated request, never from the submitted data.
     *
     * A real change is audited (lab.vulnerable_mode_changed) in the same
     * transaction, with the previous value read under the row lock, so a
     * failed save leaves no entry and concurrent changes cannot record a
     * stale previous value. Saving the value it already has writes no entry.
     */
    public function updateVulnerableMode(UpdateVulnerableModeRequest $request): RedirectResponse
    {
        $enabled = $request->boolean('vulnerable_mode_enabled');
        $administrator = $request->user();
        $administratorId = $administrator->getKey();

        try {
            DB::transaction(function () use ($enabled, $administrator, $administratorId): void {
                $setting = LabControlSetting::query()->lockForUpdate()->find(LabControlSetting::SINGLETON_ID)
                    ?? (new LabControlSetting)->forceFill(['id' => LabControlSetting::SINGLETON_ID]);
                $previous = $setting->exists ? $setting->vulnerable_mode_enabled : null;

                $setting->forceFill([
                    'vulnerable_mode_enabled' => $enabled,
                    'updated_by_user_id' => $administratorId,
                ])->save();

                if ($previous !== $enabled) {
                    // A missing setting row has no previous value to record.
                    AuditLog::record(AuditAction::LabVulnerableModeChanged, $administrator, null, array_filter(
                        ['from' => $previous, 'to' => $enabled],
                        fn (?bool $value): bool => $value !== null,
                    ));
                }
            });
        } catch (PDOException) {
            Log::warning('The Vulnerable Mode setting could not be saved.', ['administrator_id' => $administratorId]);

            return redirect()->route('admin.lab-controls.show')
                ->withErrors(['vulnerable_mode' => 'The Vulnerable Mode setting could not be saved. It has not been changed.']);
        }

        Log::info('Vulnerable Mode setting changed.', [
            'vulnerable_mode_enabled' => $enabled,
            'administrator_id' => $administratorId,
        ]);

        return redirect()->route('admin.lab-controls.show')
            ->with('status', $enabled ? 'Vulnerable Mode setting enabled.' : 'Vulnerable Mode setting disabled.');
    }
}
