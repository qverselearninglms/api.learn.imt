<?php

use App\Modules\MoodleSync\Controllers\StudentCourseController;
use App\Modules\Result\Controllers\StudentResultController;
use Illuminate\Support\Facades\Route;

/**
 * Multi-Structure Portal restructure, api-v2.md §"Student Results &
 * Courses" / §"Course Launch (SSO)".
 */
Route::prefix('me')->group(function () {
    Route::get('/courses', [StudentCourseController::class, 'myCourses']);
    Route::get('/courses/{offeringId}/launch', [StudentCourseController::class, 'launch'])->whereNumber('offeringId');

    Route::get('/results', [StudentResultController::class, 'myResults']);
    Route::get('/results/{semesterId}/download', [StudentResultController::class, 'download'])->whereNumber('semesterId');
});
