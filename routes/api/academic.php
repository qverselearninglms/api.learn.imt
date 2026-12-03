<?php

use App\Modules\Academic\Controllers\AcademicSessionController;
use App\Modules\Academic\Controllers\CohortController;
use App\Modules\Academic\Controllers\DepartmentController;
use App\Modules\Academic\Controllers\FacultyController;
use App\Modules\Academic\Controllers\LevelController;
use App\Modules\Academic\Controllers\MajorProgramController;
use App\Modules\Academic\Controllers\ProgramController;
use App\Modules\Academic\Controllers\SemesterController;
use App\Modules\StructureDeletion\Controllers\StructureDeletionController;
use Illuminate\Support\Facades\Route;

// Major-Program Scoping, README.md §4.A / API_CONTRACTS.md §6.
Route::prefix('major-programs')->group(function () {
    Route::get('/', [MajorProgramController::class, 'index']);
    Route::post('/', [MajorProgramController::class, 'store']);
    Route::get('/{majorProgram}', [MajorProgramController::class, 'show'])->whereNumber('majorProgram');
    Route::patch('/{majorProgram}', [MajorProgramController::class, 'update'])->whereNumber('majorProgram');
    Route::delete('/{majorProgram}', [MajorProgramController::class, 'destroy'])->whereNumber('majorProgram');
});

// Program Structure Depth — sandbox/program-structure-depth/API_CONTRACTS.md §2.
Route::prefix('cohorts')->group(function () {
    Route::get('/', [CohortController::class, 'index']);
    Route::post('/', [CohortController::class, 'store']);
    Route::patch('/{cohort}', [CohortController::class, 'update'])->whereNumber('cohort');
    Route::post('/{cohort}/transition', [CohortController::class, 'transition'])->whereNumber('cohort');
    Route::delete('/{cohort}', [CohortController::class, 'destroy'])->whereNumber('cohort');
});

Route::prefix('faculties')->group(function () {
    // Literal route before the {faculty} wildcard.
    Route::get('/eligible-deans', [FacultyController::class, 'eligibleDeans']);

    Route::get('/', [FacultyController::class, 'index']);
    Route::post('/', [FacultyController::class, 'store']);
    Route::get('/{faculty}', [FacultyController::class, 'show'])->whereNumber('faculty');
    Route::patch('/{faculty}', [FacultyController::class, 'update'])->whereNumber('faculty');
    Route::delete('/{faculty}', [FacultyController::class, 'destroy'])->whereNumber('faculty');
});

Route::prefix('departments')->group(function () {
    Route::get('/', [DepartmentController::class, 'index']);
    Route::post('/', [DepartmentController::class, 'store']);
    Route::get('/{department}', [DepartmentController::class, 'show'])->whereNumber('department');
    Route::patch('/{department}', [DepartmentController::class, 'update'])->whereNumber('department');
    Route::delete('/{department}', [DepartmentController::class, 'destroy'])->whereNumber('department');
});

Route::prefix('programs')->group(function () {
    Route::get('/', [ProgramController::class, 'index']);
    Route::post('/', [ProgramController::class, 'store']);
    Route::get('/{program}', [ProgramController::class, 'show'])->whereNumber('program');
    Route::patch('/{program}', [ProgramController::class, 'update'])->whereNumber('program');
    Route::delete('/{program}', [ProgramController::class, 'destroy'])->whereNumber('program');
});

Route::prefix('levels')->group(function () {
    Route::get('/', [LevelController::class, 'index']);
    Route::post('/', [LevelController::class, 'store']);
    Route::patch('/{level}', [LevelController::class, 'update'])->whereNumber('level');
});

Route::prefix('sessions')->group(function () {
    // Literal route before the {session} wildcard.
    Route::get('/active', [AcademicSessionController::class, 'active']);

    Route::get('/', [AcademicSessionController::class, 'index']);
    Route::post('/', [AcademicSessionController::class, 'store']);
    Route::get('/{session}', [AcademicSessionController::class, 'show'])->whereNumber('session');
    Route::patch('/{session}', [AcademicSessionController::class, 'update'])->whereNumber('session');
    Route::patch('/{session}/activate', [AcademicSessionController::class, 'activate'])->whereNumber('session');
    Route::delete('/{session}', [AcademicSessionController::class, 'destroy'])->whereNumber('session');
});

Route::prefix('semesters')->group(function () {
    Route::get('/active', [SemesterController::class, 'active']);

    Route::get('/', [SemesterController::class, 'index']);
    Route::post('/', [SemesterController::class, 'store']);
    Route::get('/{semester}', [SemesterController::class, 'show'])->whereNumber('semester');
    Route::patch('/{semester}', [SemesterController::class, 'update'])->whereNumber('semester');
    Route::patch('/{semester}/activate', [SemesterController::class, 'activate'])->whereNumber('semester');
    Route::delete('/{semester}', [SemesterController::class, 'destroy'])->whereNumber('semester');
});

// Smart delete for academic-structure records — docs/structure-deletion/API_CONTRACT.md.
// super_admin only (checked in the controller/request); unknown {type} is a coded 404 from the resolver.
Route::prefix('structure/{type}/{id}')->where(['type' => '[a-z_]+', 'id' => '[0-9]+'])->group(function () {
    Route::get('/delete-impact', [StructureDeletionController::class, 'impact']);
    Route::post('/delete', [StructureDeletionController::class, 'destroy']);
});
