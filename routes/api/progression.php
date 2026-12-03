<?php

use App\Modules\Progression\Controllers\PromotionPolicyController;
use App\Modules\Progression\Controllers\PromotionRunController;
use App\Modules\Progression\Controllers\RegistrationContextController;
use App\Modules\Progression\Controllers\SessionLockController;
use App\Modules\Progression\Controllers\StandingController;
use Illuminate\Support\Facades\Route;

/** Session promotion, session standing and carryovers (A47). Mixed top-level prefixes, per the shared contract. */
Route::prefix('promotion-policies')->group(function () {
    Route::get('/{majorProgramId}', [PromotionPolicyController::class, 'show'])->whereNumber('majorProgramId');
    Route::put('/{majorProgramId}', [PromotionPolicyController::class, 'update'])->whereNumber('majorProgramId');
});

Route::prefix('semesters')->whereNumber('id')->group(function () {
    Route::get('/{id}/rollover-readiness', [SessionLockController::class, 'semesterReadiness']);
    Route::post('/{id}/lock', [SessionLockController::class, 'lockSemester']);
    Route::post('/{id}/activate', [SessionLockController::class, 'activateSemester']);
});

Route::prefix('academic-sessions')->whereNumber('id')->group(function () {
    Route::get('/{id}/delete-preview', [\App\Modules\Academic\Controllers\AcademicSessionController::class, 'deletePreview']);
    Route::post('/{id}/delete', [\App\Modules\Academic\Controllers\AcademicSessionController::class, 'deleteWithSemesters']);
    Route::get('/{id}/close-readiness', [SessionLockController::class, 'sessionReadiness']);
    Route::post('/{id}/lock', [SessionLockController::class, 'lockSession']);
    Route::get('/{id}/open-readiness', [SessionLockController::class, 'openReadiness']);
    Route::post('/{id}/activate', [SessionLockController::class, 'activateSession']);
});

/** Two-phase progression (2026-11-24) — phase-1 "open the next session" history. */
Route::get('/session-transitions', [SessionLockController::class, 'transitions']);
// Session move-on repair (2026-11-28).
Route::get('/session-repair/preview', [\App\Modules\Progression\Controllers\SessionRepairController::class, 'preview']);
Route::post('/session-repair/apply', [\App\Modules\Progression\Controllers\SessionRepairController::class, 'apply']);

Route::prefix('promotion-runs')->group(function () {
    Route::post('/', [PromotionRunController::class, 'store']);
    Route::get('/', [PromotionRunController::class, 'index']);
    Route::get('/{run}', [PromotionRunController::class, 'show'])->whereNumber('run');
    Route::get('/{run}/items', [PromotionRunController::class, 'items'])->whereNumber('run');
    Route::patch('/{run}/items/{itemId}', [PromotionRunController::class, 'overrideItem'])->whereNumber(['run', 'itemId']);
    Route::post('/{run}/items/bulk-override', [PromotionRunController::class, 'bulkOverride'])->whereNumber('run');
    Route::post('/{run}/refresh', [PromotionRunController::class, 'refresh'])->whereNumber('run');
    Route::post('/{run}/commit', [PromotionRunController::class, 'commit'])->whereNumber('run');
    Route::post('/{run}/reverse', [PromotionRunController::class, 'reverse'])->whereNumber('run');
    Route::post('/{run}/discard', [PromotionRunController::class, 'discard'])->whereNumber('run');
});

Route::get('/students/{studentId}/session-standings', [StandingController::class, 'byStudent'])->whereNumber('studentId');
Route::get('/students/{studentId}/outstanding-courses', [StandingController::class, 'outstandingCoursesByStudent'])->whereNumber('studentId');

Route::prefix('session-standings')->whereNumber('id')->group(function () {
    Route::post('/{id}/debt-override', [StandingController::class, 'setDebtOverride']);
    Route::delete('/{id}/debt-override', [StandingController::class, 'clearDebtOverride']);
});

Route::prefix('me')->group(function () {
    Route::get('/session-standings', [StandingController::class, 'me']);
    Route::get('/registration-context', [RegistrationContextController::class, 'show']);
    Route::get('/outstanding-courses', [StandingController::class, 'meOutstandingCourses']);
});
