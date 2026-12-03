<?php

use App\Modules\Timetable\Controllers\AcademicCalendarController;
use Illuminate\Support\Facades\Route;

Route::get('/sessions/active', [AcademicCalendarController::class, 'activeSession']);
Route::get('/sessions/{id}', [AcademicCalendarController::class, 'session'])->whereNumber('id');
Route::get('/sessions', [AcademicCalendarController::class, 'sessions']);

Route::get('/semesters/active', [AcademicCalendarController::class, 'activeSemester']);

Route::get('/events', [AcademicCalendarController::class, 'events']);

Route::get('/', [AcademicCalendarController::class, 'current']);
