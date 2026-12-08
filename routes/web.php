<?php

use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\HistoryController as AdminHistoryController;
use App\Http\Controllers\Admin\LabControlsController;
use App\Http\Controllers\Admin\LabDataResetController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemonstrationController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\Platform\AuditLogController;
use App\Http\Controllers\Platform\DashboardController as PlatformDashboardController;
use App\Http\Controllers\StudentDashboardController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

// There is intentionally no registration or password-reset route:
// accounts are created by administrators (or `php artisan sqliguard:create-admin`).
Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware(['auth', 'auth.session'])->group(function () {
    Route::post('logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Shared SQL injection demonstrations (both roles). Each run opens a fresh
    // lab database connection, so execution is rate limited per user.
    Route::middleware('role:administrator,student')->prefix('demonstrations')->name('demonstrations.')->group(function () {
        Route::get('/', [DemonstrationController::class, 'index'])->name('index');
        Route::get('{demonstration}', [DemonstrationController::class, 'show'])->name('show');
        Route::post('{demonstration}', [DemonstrationController::class, 'run'])
            ->middleware('throttle:demonstrations')
            ->name('run');
    });

    // Demonstration history. Read-only: there are no write routes.
    Route::prefix('history')->name('history.')->group(function () {
        // The personal list (Administrators and Students; Super Admins run no demonstrations).
        Route::get('/', [HistoryController::class, 'index'])
            ->middleware('role:administrator,student')
            ->name('index');

        // One record. All History links here, so Super Admins may open it too;
        // ComparisonRecordPolicy limits Students to their own records. The ID is
        // limited to digits within the bigint range, so anything else is a 404
        // rather than a database error.
        Route::get('{comparisonRecord}', [HistoryController::class, 'show'])
            ->middleware('role:super_administrator,administrator,student')
            ->where('comparisonRecord', '[0-9]{1,18}')
            ->name('show');
    });

    Route::middleware('role:student')->prefix('student')->name('student.')->group(function () {
        Route::get('dashboard', StudentDashboardController::class)->name('dashboard');
    });

    // Administration shared by Super Admins and Administrators. Each action is
    // also authorized against its policy.
    Route::middleware('role:super_administrator,administrator')->prefix('admin')->name('admin.')->group(function () {
        // Account management. UserPolicy limits each role to the accounts it
        // manages; Super Admins are never created here.
        Route::resource('users', UserController::class)->except(['show', 'destroy']);
        Route::patch('users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
        Route::patch('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');

        Route::get('history', [AdminHistoryController::class, 'index'])->name('history.index');

        // Lab Controls: the Vulnerable Mode setting. It can only make
        // Vulnerable Mode stricter; it never applies outside `local`.
        Route::get('lab-controls', [LabControlsController::class, 'show'])->name('lab-controls.show');
        Route::patch('lab-controls/vulnerable-mode', [LabControlsController::class, 'updateVulnerableMode'])
            ->middleware('throttle:lab-controls')
            ->name('lab-controls.vulnerable-mode.update');

        // Lab Controls: restore the fictitious lab demonstration data (typed confirmation).
        Route::post('lab-controls/lab-data/reset', LabDataResetController::class)
            ->middleware('throttle:lab-data-reset')
            ->name('lab-controls.lab-data.reset');
    });

    Route::middleware('role:administrator')->prefix('admin')->name('admin.')->group(function () {
        Route::get('dashboard', AdminDashboardController::class)->name('dashboard');
    });

    // Super Admin platform pages: the Super Admin's landing page and the audit
    // log. Read-only: there are no write routes; both are also authorized
    // against their policies.
    Route::middleware('role:super_administrator')->prefix('platform')->name('platform.')->group(function () {
        Route::get('dashboard', PlatformDashboardController::class)->name('dashboard');
        Route::get('audit-log', [AuditLogController::class, 'index'])->name('audit-log.index');
    });
});
