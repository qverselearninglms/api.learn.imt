<?php

use App\Modules\Insights\Controllers\MyInsightsController;
use App\Modules\Insights\Controllers\StaffInsightsController;
use Illuminate\Support\Facades\Route;

// Insights & personalisation (2026-12-14). Every signed-in user: own data only.
Route::post('/events', [MyInsightsController::class, 'events'])->middleware('throttle:60,1,insight-events');
Route::get('/me', [MyInsightsController::class, 'show']);
Route::put('/me/preferences', [MyInsightsController::class, 'preferences']);
Route::delete('/me/data', [MyInsightsController::class, 'clear']);
Route::post('/me/feedback', [MyInsightsController::class, 'feedback'])->middleware('throttle:60,1,insight-feedback');

// Tutors: students in their own courses. Super admin: everything.
Route::get('/tutor/at-risk', [StaffInsightsController::class, 'tutorAtRisk']);
Route::post('/predictions/{prediction}/actions', [StaffInsightsController::class, 'act'])->whereNumber('prediction');
Route::prefix('admin')->group(function () {
    Route::get('/overview', [StaffInsightsController::class, 'overview']);
    Route::get('/at-risk', [StaffInsightsController::class, 'atRisk']);
    Route::put('/settings', [StaffInsightsController::class, 'updateSettings']);
    Route::post('/run', [StaffInsightsController::class, 'run'])->middleware('throttle:3,1,insight-run');
});
