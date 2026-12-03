<?php

use App\Modules\Timetable\Controllers\ExamScheduleController;
use App\Modules\Timetable\Controllers\ScheduleController;
use App\Modules\Timetable\Controllers\VenueController;
use Illuminate\Support\Facades\Route;

Route::prefix('schedules')->group(function () {
    // Literal routes before the {id} wildcard.
    Route::get('/offering/{offeringId}', [ScheduleController::class, 'byOffering'])->whereNumber('offeringId');
    Route::get('/semester/{semesterId}', [ScheduleController::class, 'bySemester'])->whereNumber('semesterId');
    Route::get('/lecturer/{lecturerId}', [ScheduleController::class, 'byLecturer'])->whereNumber('lecturerId');

    Route::get('/', [ScheduleController::class, 'index']);
    Route::post('/', [ScheduleController::class, 'store']);
    Route::get('/{id}', [ScheduleController::class, 'show'])->whereNumber('id');
    Route::put('/{id}', [ScheduleController::class, 'update'])->whereNumber('id');
    Route::delete('/{id}', [ScheduleController::class, 'destroy'])->whereNumber('id');
});

Route::get('/my', [ScheduleController::class, 'my']);
Route::get('/student/{studentId}', [ScheduleController::class, 'student'])->whereNumber('studentId');
Route::get('/lecturer/{lecturerId}', [ScheduleController::class, 'lecturer'])->whereNumber('lecturerId');

Route::get('/venue-availability', [ScheduleController::class, 'venueAvailability']);

/**
 * Exam Timetable — sandbox/exam-timetable/. Venue is its own entity here
 * (capacity-aware CRUD), distinct from the plain venue-NAME autocomplete
 * above at /venue-availability's sibling — that one moved to
 * /venues/names (BACKEND_WORK_STILL_NEEDED (2026-09-14) A1, "Option 1").
 * /names is literal and registered before the {venue} wildcard, same
 * ordering convention as the rest of this file.
 */
Route::prefix('venues')->group(function () {
    Route::get('/names', [ScheduleController::class, 'venueNames']);

    Route::get('/', [VenueController::class, 'index']);
    Route::post('/', [VenueController::class, 'store']);
    Route::patch('/{venue}', [VenueController::class, 'update'])->whereNumber('venue');
    Route::delete('/{venue}', [VenueController::class, 'destroy'])->whereNumber('venue');
});

Route::prefix('exams')->group(function () {
    // Literal routes before the {exam} wildcard.
    Route::get('/my', [ExamScheduleController::class, 'my']);
    Route::get('/check-conflict', [ExamScheduleController::class, 'checkConflict']);

    Route::get('/', [ExamScheduleController::class, 'index']);
    Route::post('/', [ExamScheduleController::class, 'store']);
    Route::patch('/{exam}', [ExamScheduleController::class, 'update'])->whereNumber('exam');
    Route::delete('/{exam}', [ExamScheduleController::class, 'destroy'])->whereNumber('exam');
});
