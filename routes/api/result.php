<?php

use App\Modules\Result\Controllers\AdjustmentController;
use App\Modules\Result\Controllers\AnalyticsController;
use App\Modules\Result\Controllers\MoodlePullController;
use App\Modules\Result\Controllers\ResultConfigController;
use App\Modules\Result\Controllers\ResultPublishController;
use App\Modules\Result\Controllers\ResultSheetController;
use App\Modules\Result\Controllers\StudentResultStatusController;
use App\Modules\Result\Controllers\CgpaController;
use App\Modules\Result\Controllers\GradeController;
use App\Modules\Result\Controllers\GradeScaleController;
use Illuminate\Support\Facades\Route;

// ── Results from Moodle (contract C7) ─────────────────────────────────────
Route::prefix('moodle')->group(function () {
    Route::post('/pull', [MoodlePullController::class, 'start']);
    Route::get('/pull-jobs', [MoodlePullController::class, 'index']);
    Route::get('/pull-jobs/{job}', [MoodlePullController::class, 'show'])->whereNumber('job');
});

Route::prefix('offerings')->whereNumber('offeringId')->group(function () {
    Route::get('/', [ResultSheetController::class, 'offerings']);
    Route::get('/{offeringId}/sheet', [ResultSheetController::class, 'sheet']);
    Route::get('/{offeringId}/grade-items', [ResultSheetController::class, 'gradeItems']);
    Route::patch('/{offeringId}/grade-items/{moodleGradeItemId}', [ResultSheetController::class, 'mapItem'])->whereNumber('moodleGradeItemId');
    Route::post('/{offeringId}/submit', [ResultSheetController::class, 'submit']);
    Route::post('/{offeringId}/approve', [ResultSheetController::class, 'approve']);
    Route::post('/{offeringId}/reject', [ResultSheetController::class, 'reject']);
    Route::post('/{offeringId}/reopen', [ResultSheetController::class, 'reopen']);
    Route::post('/{offeringId}/adjustments/preview', [AdjustmentController::class, 'preview']);
    Route::get('/{offeringId}/adjustments', [AdjustmentController::class, 'history']);
    Route::post('/{offeringId}/adjustments', [AdjustmentController::class, 'store']);
});

Route::prefix('adjustments')->whereNumber('batchId')->group(function () {
    Route::get('/', [AdjustmentController::class, 'queue']);
    Route::post('/{batchId}/approve', [AdjustmentController::class, 'approve']);
    Route::post('/{batchId}/reject', [AdjustmentController::class, 'reject']);
    Route::post('/{batchId}/revert', [AdjustmentController::class, 'revert']);
});

Route::get('/publish/preview', [ResultPublishController::class, 'preview']);

Route::prefix('grading-schemes')->group(function () {
    Route::get('/', [ResultConfigController::class, 'index']);
    Route::post('/', [ResultConfigController::class, 'store']);
    Route::get('/resolve', [ResultConfigController::class, 'resolve']);
    Route::get('/{id}', [ResultConfigController::class, 'show'])->whereNumber('id');
    Route::patch('/{id}', [ResultConfigController::class, 'update'])->whereNumber('id');
    Route::delete('/{id}', [ResultConfigController::class, 'destroy'])->whereNumber('id');
    Route::get('/{id}/grade-scales', [ResultConfigController::class, 'scales'])->whereNumber('id');
    Route::post('/{id}/grade-scales', [ResultConfigController::class, 'storeScale'])->whereNumber('id');
    Route::patch('/{id}/grade-scales/{scaleId}', [ResultConfigController::class, 'updateScale'])->whereNumber('id')->whereNumber('scaleId');
    Route::delete('/{id}/grade-scales/{scaleId}', [ResultConfigController::class, 'destroyScale'])->whereNumber('id')->whereNumber('scaleId');
});

Route::get('/policies/{majorProgramId}', [ResultConfigController::class, 'policy'])->whereNumber('majorProgramId');
Route::put('/policies/{majorProgramId}', [ResultConfigController::class, 'updatePolicy'])->whereNumber('majorProgramId');
Route::patch('/programs/{programId}/grading-scheme', [ResultConfigController::class, 'overrideProgram'])->whereNumber('programId');
Route::get('/students/me/result-status', [StudentResultStatusController::class, 'show']);

Route::patch('/grades/{gradeId}/adjust', [AdjustmentController::class, 'adjustGrade'])->whereNumber('gradeId');
Route::post('/grades/{gradeId}/amend', [ResultPublishController::class, 'amend'])->whereNumber('gradeId');

Route::prefix('grade-scales')->group(function () {
    Route::get('/', [GradeScaleController::class, 'index']);
    Route::post('/', [GradeScaleController::class, 'store']);
    Route::patch('/{gradeScale}', [GradeScaleController::class, 'update'])->whereNumber('gradeScale');
    Route::delete('/{gradeScale}', [GradeScaleController::class, 'destroy'])->whereNumber('gradeScale');
});

Route::prefix('grades')->group(function () {
    // Literal routes before the {grade} wildcard.
    Route::get('/distribution', [AnalyticsController::class, 'gradeDistribution']);
    Route::get('/grouped', [AnalyticsController::class, 'grouped']);
    Route::get('/student/{studentId}', [GradeController::class, 'byStudent'])->whereNumber('studentId');
    Route::get('/course/{courseId}/semester/{semesterId}', [GradeController::class, 'byCourseAndSemester'])
        ->whereNumber('courseId')->whereNumber('semesterId');
    Route::post('/bulk', [GradeController::class, 'bulkStore']);
    Route::post('/publish/{semesterId}', [GradeController::class, 'publish'])->whereNumber('semesterId');
    // B25/brief item 9 — a SESSION-structured major program has no semester
    // to name in the path; this resolves the session's one auto-managed
    // semester and publishes exactly the same way.
    Route::post('/publish/session/{academicSessionId}', [GradeController::class, 'publishBySession'])->whereNumber('academicSessionId');

    Route::get('/', [GradeController::class, 'index']);
    Route::post('/', [GradeController::class, 'store']);
    Route::get('/{grade}', [GradeController::class, 'show'])->whereNumber('grade');
    Route::patch('/{grade}', [GradeController::class, 'update'])->whereNumber('grade');
    Route::patch('/{grade}/submit', [GradeController::class, 'submit'])->whereNumber('grade');
    Route::patch('/{grade}/approve', [GradeController::class, 'approve'])->whereNumber('grade');
    Route::patch('/{grade}/reject', [GradeController::class, 'reject'])->whereNumber('grade');
});

Route::prefix('cgpa')->group(function () {
    Route::get('/trends', [AnalyticsController::class, 'cgpaTrends']);
    Route::get('/student/{studentId}', [CgpaController::class, 'byStudent'])->whereNumber('studentId');
    Route::post('/calculate/{studentId}/{semesterId}', [CgpaController::class, 'calculate'])
        ->whereNumber('studentId')->whereNumber('semesterId');
});

Route::prefix('programs')->group(function () {
    Route::get('/performance', [AnalyticsController::class, 'programPerformance']);
});

Route::prefix('students')->group(function () {
    Route::get('/top-performers', [AnalyticsController::class, 'topPerformers']);
});

Route::prefix('reports')->group(function () {
    Route::get('/director-grade-summary', [AnalyticsController::class, 'directorGradeSummary']);
});

Route::get('/dashboard', [AnalyticsController::class, 'dashboard']);
