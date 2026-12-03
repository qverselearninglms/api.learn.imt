<?php

use App\Modules\ExamClearance\Controllers\ExamClearanceController;
use App\Modules\ExamClearance\Controllers\ExamClearanceLmsActivityController;
use Illuminate\Support\Facades\Route;

/**
 * Exam clearance (tuition) + Moodle exam lock —
 * docs/two-phase-progression/API_CONTRACTS.md §6. Mixed top-level prefixes
 * (me, students, exam-clearance), registered inside auth:api like
 * progression.php.
 */
Route::get('/me/exam-clearance', [ExamClearanceController::class, 'me']);
Route::get('/students/{studentId}/exam-clearance', [ExamClearanceController::class, 'forStudent'])->whereNumber('studentId');

Route::prefix('exam-clearance')->group(function () {
    Route::get('/', [ExamClearanceController::class, 'index']);
    Route::get('/export', [ExamClearanceController::class, 'export']);
    Route::post('/overrides', [ExamClearanceController::class, 'storeOverride']);
    Route::delete('/overrides/{id}', [ExamClearanceController::class, 'destroyOverride'])->whereNumber('id');
    Route::post('/lms-sync', [ExamClearanceController::class, 'startLmsSync']);
    Route::get('/lms-sync', [ExamClearanceController::class, 'lmsStatus']);
    // §7 LMS exam activities (Restrict access checklist + plugin-backed one-click restriction).
    Route::get('/lms-activities', [ExamClearanceLmsActivityController::class, 'index']);
    Route::post('/lms-activities/restrict', [ExamClearanceLmsActivityController::class, 'restrict']);
    Route::post('/lms-activities/restrict-all', [ExamClearanceLmsActivityController::class, 'restrictAll']);
});
