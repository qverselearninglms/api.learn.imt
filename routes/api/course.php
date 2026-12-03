<?php

use App\Modules\Course\Controllers\CourseController;
use App\Modules\Course\Controllers\CourseOfferingController;
use App\Modules\Course\Controllers\CurriculumOfferingController;
use Illuminate\Support\Facades\Route;

Route::prefix('programs')->group(function () {
    Route::get('/{programId}', [CourseController::class, 'programCourses'])->whereNumber('programId');
    Route::post('/{programId}', [CourseController::class, 'assignProgramCourse'])->whereNumber('programId');
    Route::delete('/{programId}/{courseId}', [CourseController::class, 'removeProgramCourse'])
        ->whereNumber('programId')->whereNumber('courseId');
});

/**
 * DEPRECATED (backend handoff, 2026-09-11) — both this group and
 * offerings/{offering}/schedules below address the exact same
 * ClassSchedule table as routes/api/timetable.php's fuller CRUD (conflict
 * detection, venue availability, role-aware "my timetable" reads). The
 * frontend has already standardized on /timetable/schedules/* as
 * canonical; nothing currently calls this course-scoped surface. Left
 * registered (not removed) since no caller has been told to stop.
 */
Route::prefix('schedules')->group(function () {
    Route::patch('/{schedule}', [CourseOfferingController::class, 'updateSchedule'])->whereNumber('schedule');
    Route::delete('/{schedule}', [CourseOfferingController::class, 'destroySchedule'])->whereNumber('schedule');
});

// Course groups: General Studies, Digital Orientation... (2026-11-28).
Route::prefix('groups')->group(function () {
    Route::get('/', [\App\Modules\Course\Controllers\CourseGroupController::class, 'index']);
    Route::post('/', [\App\Modules\Course\Controllers\CourseGroupController::class, 'store']);
    Route::patch('/{id}', [\App\Modules\Course\Controllers\CourseGroupController::class, 'update'])->whereNumber('id');
    Route::put('/{id}/categories/{moodleCategoryId}', [\App\Modules\Course\Controllers\CourseGroupController::class, 'setCategory'])->whereNumber('id')->whereNumber('moodleCategoryId');
    Route::post('/{id}/sync', [\App\Modules\Course\Controllers\CourseGroupController::class, 'sync'])->whereNumber('id');
});

// Lecturers are assigned to courses, for every session (2026-11-27).
Route::prefix('lecturer-assignments')->group(function () {
    Route::get('/', [\App\Modules\Course\Controllers\CourseLecturerController::class, 'index']);
    Route::get('/courses', [\App\Modules\Course\Controllers\CourseLecturerController::class, 'courses']);
    Route::post('/', [\App\Modules\Course\Controllers\CourseLecturerController::class, 'store']);
    Route::patch('/{id}', [\App\Modules\Course\Controllers\CourseLecturerController::class, 'update'])->whereNumber('id');
    Route::delete('/{id}', [\App\Modules\Course\Controllers\CourseLecturerController::class, 'destroy'])->whereNumber('id');
});

Route::prefix('offerings')->group(function () {
    // Curriculum offerings (2026-11-25): make a session's offerings from the curriculum.
    Route::post('/generate', [CurriculumOfferingController::class, 'generate']);
    Route::get('/', [CourseOfferingController::class, 'index']);
    Route::post('/', [CourseOfferingController::class, 'store']);
    Route::get('/{offering}', [CourseOfferingController::class, 'show'])->whereNumber('offering');
    Route::patch('/{offering}', [CourseOfferingController::class, 'update'])->whereNumber('offering');
    Route::delete('/{offering}', [CourseOfferingController::class, 'destroy'])->whereNumber('offering');

    Route::post('/{offering}/lecturers', [CourseOfferingController::class, 'assignLecturer'])->whereNumber('offering');
    Route::delete('/{offering}/lecturers/{lecturerId}', [CourseOfferingController::class, 'removeLecturer'])
        ->whereNumber('offering')->whereNumber('lecturerId');

    // DEPRECATED — see the /schedules prefix group's comment above; same ClassSchedule table, /timetable/schedules/* is canonical.
    Route::get('/{offering}/schedules', [CourseOfferingController::class, 'listSchedules'])->whereNumber('offering');
    Route::post('/{offering}/schedules', [CourseOfferingController::class, 'createSchedule'])->whereNumber('offering');
});

Route::get('/', [CourseController::class, 'index']);
Route::post('/', [CourseController::class, 'store']);
Route::get('/{course}', [CourseController::class, 'show'])->whereNumber('course');
Route::patch('/{course}', [CourseController::class, 'update'])->whereNumber('course');
Route::delete('/{course}', [CourseController::class, 'destroy'])->whereNumber('course');

Route::get('/{course}/prerequisites', [CourseController::class, 'prerequisites'])->whereNumber('course');
Route::post('/{course}/prerequisites', [CourseController::class, 'addPrerequisite'])->whereNumber('course');
Route::delete('/{courseId}/prerequisites/{prerequisiteId}', [CourseController::class, 'removePrerequisite'])
    ->whereNumber('courseId')->whereNumber('prerequisiteId');
