<?php

use App\Http\Controllers\Api\ResourceController;
use App\Modules\Admission\Controllers\AdmissionController;
use App\Modules\Admission\Controllers\AdmissionStageProgressController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::prefix('auth')->group(base_path('routes/api/auth.php'));
    Route::middleware('auth:api')->prefix('ai')->group(base_path('routes/api/ai.php'));
    Route::middleware('auth:api')->prefix('insights')->group(base_path('routes/api/insights.php'));

    Route::middleware('auth:api')
        ->prefix('users')
        ->group(base_path('routes/api/user.php'));

    Route::middleware('auth:api')
        ->prefix('students')
        ->group(base_path('routes/api/student.php'));

    Route::prefix('admissions')->group(base_path('routes/api/admission.php'));

    // Singular "admission" prefix, distinct from the "admissions" resource
    // above — Student Admission Progress spec §3's aggregate endpoint.
    Route::middleware('auth:api')->prefix('admission')->group(function () {
        Route::get('/student', [AdmissionController::class, 'studentAggregate']);
        Route::post('/major-program-choice', [AdmissionController::class, 'submitMajorProgramChoice']);
        Route::post('/program-choice', [AdmissionController::class, 'submitProgramChoice']);

        // Dynamic Admission, API_CONTRACTS.md §4.
        Route::get('/diagnostics/stages', [AdmissionStageProgressController::class, 'diagnose']);
        Route::prefix('me/stages')->group(function () {
            Route::get('/', [AdmissionStageProgressController::class, 'index']);
            Route::post('/{key}/acknowledge', [AdmissionStageProgressController::class, 'acknowledge']);
            Route::post('/{key}/documents', [AdmissionStageProgressController::class, 'uploadDocuments']);
            Route::delete('/{key}/documents/{docKey}', [AdmissionStageProgressController::class, 'deleteDocument']);
            Route::post('/{key}/payments/initiate', [AdmissionStageProgressController::class, 'initiatePayment'])->middleware('idempotent');
        });
    });

    // No blanket auth:api here (same pattern as the admissions group above) —
    // POST /fees/payments/webhook must stay reachable without a portal JWT
    // (Credo calls it, signature-verified in-controller instead); fee.php
    // wraps every other route in its own auth:api group.
    Route::prefix('fees')->group(base_path('routes/api/fee.php'));

    // Payment routing (proposal, 2026-09-29) — a separate top-level
    // /payments prefix (not nested under /fees), matching the proposal's
    // own paths exactly (/payments/gateways, /payments/banks, etc).
    Route::prefix('payments')->group(base_path('routes/api/payment_routing.php'));

    Route::middleware('auth:api')
        ->prefix('audit')
        ->group(base_path('routes/api/audit.php'));

    Route::middleware('auth:api')
        ->prefix('academic')
        ->group(base_path('routes/api/academic.php'));

    Route::middleware('auth:api')
        ->prefix('demographics')
        ->group(base_path('routes/api/demographics.php'));

    Route::middleware('auth:api')
        ->prefix('academic-structure')
        ->group(base_path('routes/api/academic_structure.php'));

    Route::middleware('auth:api')
        ->prefix('grading-schemes')
        ->group(base_path('routes/api/grading_scheme.php'));

    Route::middleware('auth:api')
        ->prefix('courses')
        ->group(base_path('routes/api/course.php'));

    Route::middleware('auth:api')
        ->prefix('enrollments')
        ->group(base_path('routes/api/enrollment.php'));

    Route::middleware('auth:api')
        ->prefix('documents')
        ->group(base_path('routes/api/document.php'));

    // NOTE: middleware must be ONE array — chaining ->middleware() twice REPLACES the first call
    // (a 2026-09-26 regression dropped auth:api from every route in these two groups).
    Route::middleware(['auth:api', 'moodle.sync.lock'])
        ->prefix('moodle-sync')
        ->group(base_path('routes/api/moodle_sync.php'));

    Route::middleware(['auth:api', 'moodle.sync.lock:assessments'])
        ->prefix('assessments')
        ->group(base_path('routes/api/assessments.php'));

    Route::middleware('auth:api')
        ->prefix('timetable')
        ->group(base_path('routes/api/timetable.php'));

    Route::middleware('auth:api')
        ->prefix('academic-calendar')
        ->group(base_path('routes/api/academic_calendar.php'));

    Route::middleware('auth:api')
        ->prefix('calendar')
        ->group(base_path('routes/api/calendar.php'));

    Route::middleware('auth:api')
        ->prefix('clearance')
        ->group(base_path('routes/api/clearance.php'));

    Route::middleware('auth:api')
        ->prefix('hostels')
        ->group(base_path('routes/api/hostel.php'));

    Route::middleware('auth:api')
        ->prefix('results')
        ->group(base_path('routes/api/result.php'));

    // Session promotion, session standing and carryovers (A47) — mixed
    // top-level prefixes (promotion-policies, semesters, academic-sessions,
    // promotion-runs, students, session-standings, me), no shared prefix.
    Route::middleware('auth:api')->group(base_path('routes/api/progression.php'));

    // Exam clearance (tuition) + Moodle exam lock (two-phase progression §6).
    Route::middleware('auth:api')->group(base_path('routes/api/exam-clearance.php'));

    // Cross-program teaching (A49) §9 — a tutor/HOD/dean's own resolved reach.
    Route::middleware('auth:api')->get('/me/teaching-scope', [\App\Http\Controllers\Api\TeachingScopeController::class, 'show']);

    // Instance reset (A51, proposal 2026-10-05) — super_admin only (enforced
    // in the controller itself, API_CONTRACTS.md §1).
    Route::middleware('auth:api')
        ->prefix('system/instance-reset')
        ->group(base_path('routes/api/instance_reset.php'));

    // Legacy migration (odl.esut.api -> this app, 2026-11-11) - super_admin
    // only (enforced in the controller), docs/legacy-migration/API_CONTRACT.md.
    Route::middleware('auth:api')
        ->prefix('system/legacy-migration')
        ->group(base_path('routes/api/legacy_migration.php'));

    Route::middleware('auth:api')
        ->prefix('configuration')
        ->group(base_path('routes/api/configuration.php'));

    Route::middleware('auth:api')
        ->prefix('portal-settings')
        ->group(base_path('routes/api/portal_settings.php'));

    Route::middleware('auth:api')
        ->prefix('notifications')
        ->group(base_path('routes/api/notification.php'));

    Route::prefix('content')->group(base_path('routes/api/content.php'));

    // Public, read-only programme catalogue for the marketing site (no auth:api).
    Route::prefix('catalogue')->group(base_path('routes/api/catalogue.php'));

    foreach (config('api_resources', []) as $module => $resources) {
        Route::prefix($module)->group(function () use ($resources) {
            foreach ($resources as $resource => $modelClass) {
                Route::get($resource, [ResourceController::class, 'index'])->defaults('model', $modelClass);
                Route::post($resource, [ResourceController::class, 'store'])->defaults('model', $modelClass);
                Route::get("{$resource}/{record}", [ResourceController::class, 'show'])->defaults('model', $modelClass);
                Route::match(['put', 'patch'], "{$resource}/{record}", [ResourceController::class, 'update'])->defaults('model', $modelClass);
                Route::delete("{$resource}/{record}", [ResourceController::class, 'destroy'])->defaults('model', $modelClass);
            }
        });
    }
});
