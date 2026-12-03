<?php

use App\Modules\Enrollment\Controllers\AttendanceController;
use App\Modules\Enrollment\Controllers\EnrollmentController;
use App\Modules\Enrollment\Controllers\EntryTermController;
use Illuminate\Support\Facades\Route;

Route::prefix('attendance')->group(function () {
    Route::get('/schedule/{scheduleId}', [AttendanceController::class, 'bySchedule'])->whereNumber('scheduleId');
    Route::get('/student/{studentId}', [AttendanceController::class, 'byStudent'])->whereNumber('studentId');
    Route::post('/bulk', [AttendanceController::class, 'bulkStore']);
    Route::post('/', [AttendanceController::class, 'store']);
    Route::patch('/{attendance}', [AttendanceController::class, 'update'])->whereNumber('attendance');
});

// New students' entry term (admin / super admin, 2026-11-24): drop registrations
// made outside the admission session and correct the entry level.
Route::prefix('entry-term')->group(function () {
    Route::get('/', [EntryTermController::class, 'index']);
    Route::post('/drop-all', [EntryTermController::class, 'dropAll']);
    Route::get('/students/{studentId}', [EntryTermController::class, 'show'])->whereNumber('studentId');
    Route::post('/students/{studentId}/drop', [EntryTermController::class, 'drop'])->whereNumber('studentId');
    Route::patch('/students/{studentId}/level', [EntryTermController::class, 'setLevel'])->whereNumber('studentId');
    Route::patch('/students/{studentId}/admission-session', [EntryTermController::class, 'setAdmissionSession'])->whereNumber('studentId');
});

Route::get('/student/{studentId}', [EnrollmentController::class, 'byStudent'])->whereNumber('studentId');
Route::get('/offering/{offeringId}', [EnrollmentController::class, 'byOffering'])->whereNumber('offeringId');
Route::get('/trend', [EnrollmentController::class, 'trend']);
Route::post('/bulk', [EnrollmentController::class, 'bulkStore']);

Route::get('/', [EnrollmentController::class, 'index']);
Route::post('/', [EnrollmentController::class, 'store']);
Route::get('/{enrollment}', [EnrollmentController::class, 'show'])->whereNumber('enrollment');
Route::patch('/{enrollment}/drop', [EnrollmentController::class, 'drop'])->whereNumber('enrollment');
