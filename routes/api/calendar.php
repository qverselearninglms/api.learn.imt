<?php

use App\Modules\Timetable\Controllers\CalendarEventController;
use Illuminate\Support\Facades\Route;

Route::prefix('events')->group(function () {
    // Literal routes before the {id} wildcard.
    Route::get('/upcoming', [CalendarEventController::class, 'upcoming']);
    Route::get('/course/{courseOfferingId}', [CalendarEventController::class, 'byCourse'])->whereNumber('courseOfferingId');
    Route::get('/my/upcoming', [CalendarEventController::class, 'myUpcoming']);
    Route::get('/my', [CalendarEventController::class, 'my']);

    Route::get('/', [CalendarEventController::class, 'index']);
    Route::get('/{id}', [CalendarEventController::class, 'show'])->whereNumber('id');
    Route::patch('/{id}/visibility', [CalendarEventController::class, 'updateVisibility'])->whereNumber('id');
});
