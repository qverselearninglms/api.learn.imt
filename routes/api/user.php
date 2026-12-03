<?php

use App\Modules\User\Controllers\BulkImportController;
use App\Modules\User\Controllers\LecturerController;
use App\Modules\User\Controllers\StaffController;
use App\Modules\User\Controllers\StudentController;
use App\Modules\User\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', [UserController::class, 'index']);

// Literal route before the {user} wildcard.
Route::get('/stats', [UserController::class, 'stats']);

// Re-enabled 2026-08-21, CSV/TXT-only via native fgetcsv() parsing - no
// third-party dependency, so it works on whatever PHP version is actually
// live (confirmed via WHM MultiPHP Manager that this server's EasyApache
// profile has no PHP-FPM package built for any PHP 8.x version, only the
// CLI binaries - `uapi LangPHP.php_get_vhost_versions` reporting a version
// as "configured" for a domain doesn't mean FPM is even available for it).
// XLSX/XLS/XLSM support needs phpoffice/phpspreadsheet ^5.9 (the only fully
// patched line, requires PHP 8.2+) and is on hold until that FPM package
// actually exists. See UserModuleService::parseImportRows()'s doc comment.
Route::post('/bulk-import', [BulkImportController::class, 'store']);

Route::get('/{user}', [UserController::class, 'show'])->whereNumber('user');
Route::patch('/{user}', [UserController::class, 'update'])->whereNumber('user');
Route::delete('/{user}', [UserController::class, 'destroy'])->whereNumber('user');

Route::prefix('students')->group(function () {
    // Literal routes before the {student} wildcard.
    Route::get('/me', [StudentController::class, 'me']);
    // Complete your profile (2026-11-26): the student, or an admin for them.
    Route::get('/me/profile-check', [\App\Modules\User\Controllers\StudentProfileController::class, 'myCheck']);
    Route::put('/me/profile', [\App\Modules\User\Controllers\StudentProfileController::class, 'updateMine']);
    Route::post('/me/passport', [\App\Modules\User\Controllers\StudentProfileController::class, 'passportMine']);
    Route::get('/{student}/profile-check', [\App\Modules\User\Controllers\StudentProfileController::class, 'check'])->whereNumber('student');
    Route::put('/{student}/profile', [\App\Modules\User\Controllers\StudentProfileController::class, 'update'])->whereNumber('student');
    Route::post('/{student}/passport', [\App\Modules\User\Controllers\StudentProfileController::class, 'passport'])->whereNumber('student');
    Route::get('/matric/{matricNumber}', [StudentController::class, 'findByMatricNumber'])->where('matricNumber', '.*');
    Route::post('/promote/{userId}', [StudentController::class, 'promote'])->whereNumber('userId');

    Route::get('/', [StudentController::class, 'index']);
    // Placement and history (2026-11-26): admins, within their major programmes.
    Route::post('/placement/import', [\App\Modules\User\Controllers\StudentPlacementController::class, 'import']);
    // Student records check (2026-11-28).
    Route::get('/records-check', [\App\Modules\User\Controllers\StudentRecordsController::class, 'index']);
    Route::post('/records-check/fix', [\App\Modules\User\Controllers\StudentRecordsController::class, 'fix']);
    // Correct a matric number, and the Moodle username with it (2026-11-29).
    Route::post('/{student}/matric-number', [\App\Modules\User\Controllers\StudentRecordsController::class, 'changeMatric'])->whereNumber('student');
    // Current placements as a CSV in the import's format (2026-11-28).
    Route::get('/placement/export', [\App\Modules\User\Controllers\StudentPlacementController::class, 'export']);
    // Students with missing programme details (2026-11-26).
    Route::get('/programme-details', [\App\Modules\User\Controllers\StudentProgrammeDetailsController::class, 'index']);
    Route::post('/programme-details/fill', [\App\Modules\User\Controllers\StudentProgrammeDetailsController::class, 'fill']);
    // Deferment of admission (2026-12-03): students apply; admins decide.
    Route::get('/me/deferment', [\App\Modules\User\Controllers\DefermentController::class, 'mine']);
    Route::post('/me/deferment', [\App\Modules\User\Controllers\DefermentController::class, 'apply']);
    Route::post('/me/deferment/{deferment}/cancel', [\App\Modules\User\Controllers\DefermentController::class, 'cancel'])->whereNumber('deferment');
    Route::post('/me/deferment/{deferment}/documents', [\App\Modules\User\Controllers\DefermentController::class, 'addDocuments'])->whereNumber('deferment');
    Route::get('/deferments/{deferment}/documents/{document}/download', [\App\Modules\User\Controllers\DefermentController::class, 'download'])->whereNumber('deferment')->whereNumber('document');
    Route::get('/deferments', [\App\Modules\User\Controllers\DefermentController::class, 'index']);
    Route::post('/deferments/{deferment}/approve', [\App\Modules\User\Controllers\DefermentController::class, 'approve'])->whereNumber('deferment');
    Route::post('/deferments/{deferment}/reject', [\App\Modules\User\Controllers\DefermentController::class, 'reject'])->whereNumber('deferment');
    // Readmission and reinstatement (2026-12-03): admins, within their major programmes.
    Route::get('/readmission', [\App\Modules\User\Controllers\ReadmissionController::class, 'candidates']);
    Route::get('/readmission/register', [\App\Modules\User\Controllers\ReadmissionController::class, 'register']);
    Route::post('/readmissions/{readmission}/reverse', [\App\Modules\User\Controllers\ReadmissionController::class, 'reverse'])->whereNumber('readmission');
    Route::get('/{student}/readmission', [\App\Modules\User\Controllers\ReadmissionController::class, 'show'])->whereNumber('student');
    Route::post('/{student}/readmission', [\App\Modules\User\Controllers\ReadmissionController::class, 'store'])->whereNumber('student');
    Route::get('/{student}/placement', [\App\Modules\User\Controllers\StudentPlacementController::class, 'show'])->whereNumber('student');
    Route::put('/{student}/placement', [\App\Modules\User\Controllers\StudentPlacementController::class, 'update'])->whereNumber('student');
    Route::post('/{student}/history/rebuild', [\App\Modules\User\Controllers\StudentPlacementController::class, 'rebuild'])->whereNumber('student');
    Route::get('/{student}', [StudentController::class, 'show'])->whereNumber('student');
    Route::patch('/{student}', [StudentController::class, 'update'])->whereNumber('student');
});

Route::prefix('lecturers')->group(function () {
    // Literal routes before the {lecturer} wildcard.
    Route::get('/me', [LecturerController::class, 'me']);
    // tutor_onboarding_workflow.md §5 — NEW.
    Route::patch('/me/onboarding', [LecturerController::class, 'updateMyOnboarding']);
    // sandbox/tutor-moodle-sync/ — NEW 2026-09-23.
    Route::get('/me/courses/{offeringId}/launch', [LecturerController::class, 'myCourseLaunch'])->whereNumber('offeringId');

    Route::get('/', [LecturerController::class, 'index']);
    Route::post('/', [LecturerController::class, 'store']);
    Route::get('/{lecturer}', [LecturerController::class, 'show'])->whereNumber('lecturer');
    Route::patch('/{lecturer}', [LecturerController::class, 'update'])->whereNumber('lecturer');
    // tutor_onboarding_workflow.md §6 — NEW.
    Route::post('/{lecturer}/resend-invite', [LecturerController::class, 'resendInvite'])->whereNumber('lecturer');
});

Route::prefix('staff')->group(function () {
    Route::get('/', [StaffController::class, 'index']);
    Route::post('/', [StaffController::class, 'store']);
    Route::get('/{staff}', [StaffController::class, 'show'])->whereNumber('staff');
    Route::patch('/{staff}', [StaffController::class, 'update'])->whereNumber('staff');
    // Create-or-Attach, added 2026-09-23 — mirrors Lecturers' own resend-invite.
    Route::post('/{staff}/resend-invite', [StaffController::class, 'resendInvite'])->whereNumber('staff');
});
