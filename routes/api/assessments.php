<?php

use App\Modules\Assessments\Controllers\AssessmentsController;
use Illuminate\Support\Facades\Route;

// Literal routes before the {assessment} wildcard.
Route::get('/my', [AssessmentsController::class, 'my']);
Route::get('/upcoming', [AssessmentsController::class, 'upcoming']);
Route::get('/course/{courseOfferingId}/upcoming', [AssessmentsController::class, 'byCourseUpcoming'])->whereNumber('courseOfferingId');
Route::get('/course/{courseOfferingId}', [AssessmentsController::class, 'byCourse'])->whereNumber('courseOfferingId');
Route::get('/ca-preview/{offeringId}', [AssessmentsController::class, 'caPreview'])->whereNumber('offeringId');

Route::get('/sync/status', [AssessmentsController::class, 'syncStatus']);
Route::post('/sync-all', [AssessmentsController::class, 'syncAll']);
Route::post('/sync/{moodleCourseId}/retry', [AssessmentsController::class, 'retrySync'])->whereNumber('moodleCourseId');
Route::post('/sync/{moodleCourseId}', [AssessmentsController::class, 'sync'])->whereNumber('moodleCourseId');

Route::get('/', [AssessmentsController::class, 'index']);
Route::get('/{assessment}', [AssessmentsController::class, 'show'])->whereNumber('assessment');
Route::patch('/{assessment}/visibility', [AssessmentsController::class, 'updateVisibility'])->whereNumber('assessment');
Route::delete('/{assessment}', [AssessmentsController::class, 'destroy'])->whereNumber('assessment');
