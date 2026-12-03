<?php

use App\Modules\MoodleSync\Controllers\AssessmentSyncController;
use App\Modules\MoodleSync\Controllers\CalendarSyncController;
use App\Modules\MoodleSync\Controllers\CategoryAutoMapController;
use App\Modules\MoodleSync\Controllers\CategorySyncController;
use App\Modules\MoodleSync\Controllers\CohortSyncController;
use App\Modules\MoodleSync\Controllers\CourseSyncController;
use App\Modules\MoodleSync\Controllers\EnrollmentDriftController;
use App\Modules\MoodleSync\Controllers\EnrollmentSyncController;
use App\Modules\MoodleSync\Controllers\GradeSyncController;
use App\Modules\MoodleSync\Controllers\LecturerAssignmentSyncController;
use App\Modules\MoodleSync\Controllers\MoodleSetupController;
use App\Modules\MoodleSync\Controllers\ReconcileController;
use App\Modules\MoodleSync\Controllers\SsoSyncController;
use App\Modules\MoodleSync\Controllers\UserSyncController;
use Illuminate\Support\Facades\Route;

/**
 * Moodle Sync Reconcile & Reset — sandbox/moodle-sync-reconciliation/
 * API_CONTRACTS.md. {module} constrained here (not left as a free
 * wildcard) so an unknown module 404s before ever reaching the
 * controller — matches the design doc's own "any other value → 404 (the
 * route does not exist)" for reconcile, and the equivalent restriction
 * for reset's separate, smaller module list.
 */
Route::prefix('{module}')->whereIn('module', ['categories', 'courses', 'users'])->group(function () {
    Route::prefix('reconcile')->group(function () {
        Route::post('/preview', [ReconcileController::class, 'preview']);
        Route::post('/apply', [ReconcileController::class, 'apply']);
    });
});

Route::prefix('{module}')->whereIn('module', ['assessments', 'calendar', 'grades'])->group(function () {
    Route::post('/reset', [ReconcileController::class, 'reset']);
});

Route::prefix('categories')->group(function () {
    // Literal routes before the {category} wildcard.
    Route::get('/needs-mapping', [CategorySyncController::class, 'needsMapping']);
    Route::get('/health', [CategorySyncController::class, 'health']);
    Route::get('/programme-check', [CategorySyncController::class, 'programmeCheck']);
    Route::post('/programme-check/fix', [CategorySyncController::class, 'programmeCheckFix']);
    // Category auto-map (2026-10-09) — see MoodleCategoryAutoMapService.
    Route::get('/auto-map/presets', [CategoryAutoMapController::class, 'presets']);
    Route::get('/moodle-tree', [CategoryAutoMapController::class, 'moodleTree']);
    Route::post('/auto-map/preview', [CategoryAutoMapController::class, 'preview']);
    Route::post('/auto-map/apply', [CategoryAutoMapController::class, 'apply']);

    Route::post('/push', [CategorySyncController::class, 'push']);
    Route::post('/push-subtree/{rootUnitId}', [CategorySyncController::class, 'pushSubtree'])->whereNumber('rootUnitId');
    Route::post('/pull/{moodleCategoryId}', [CategorySyncController::class, 'pullOne'])->whereNumber('moodleCategoryId');
    Route::post('/pull', [CategorySyncController::class, 'pull']);
    // A41 fix, 2026-09-24 — one-off backfill/repair, see
    // MoodleSyncService::repairAcademicUnitHierarchy()'s own docblock.
    Route::post('/repair-hierarchy', [CategorySyncController::class, 'repairHierarchy']);

    Route::get('/', [CategorySyncController::class, 'index']);
    Route::get('/{category}', [CategorySyncController::class, 'show'])->whereNumber('category');
    Route::post('/{category}/resolve', [CategorySyncController::class, 'resolve'])->whereNumber('category');
    Route::delete('/{category}', [CategorySyncController::class, 'destroy'])->whereNumber('category');
});

Route::prefix('cohorts')->group(function () {
    // Literal route before the {cohort} wildcard.
    Route::post('/push', [CohortSyncController::class, 'push']);

    Route::get('/', [CohortSyncController::class, 'index']);
    Route::post('/{cohort}/sync-members', [CohortSyncController::class, 'syncMembers'])->whereNumber('cohort');
});

Route::prefix('users')->group(function () {
    // Literal routes before the {user} wildcard.
    Route::get('/unmatched', [UserSyncController::class, 'unmatched']);
    Route::get('/user/{userId}', [UserSyncController::class, 'byUser'])->whereNumber('userId');
    Route::post('/push-bulk', [UserSyncController::class, 'pushBulk']);
    Route::post('/push/{userId}', [UserSyncController::class, 'push'])->whereNumber('userId');
    Route::post('/pull/{moodleUserId}', [UserSyncController::class, 'pullOne'])->whereNumber('moodleUserId');
    Route::post('/pull', [UserSyncController::class, 'pull']);
    Route::post('/create-tutors', [UserSyncController::class, 'createTutors']);
    Route::post('/actions', [UserSyncController::class, 'actions']);

    Route::get('/', [UserSyncController::class, 'index']);
    Route::get('/{user}', [UserSyncController::class, 'show'])->whereNumber('user');
    Route::delete('/{user}', [UserSyncController::class, 'destroy'])->whereNumber('user');
});

Route::prefix('courses')->group(function () {
    // Literal route before the {course} wildcard.
    Route::get('/my', [CourseSyncController::class, 'my']);
    Route::get('/lms-check', [CourseSyncController::class, 'lmsCheck']);
    Route::post('/lms-check/fix', [CourseSyncController::class, 'lmsCheckFix']);

    Route::post('/push-bulk', [CourseSyncController::class, 'pushBulk']);
    Route::post('/push/{courseOfferingId}', [CourseSyncController::class, 'push'])->whereNumber('courseOfferingId');
    Route::post('/pull/{moodleCourseId}', [CourseSyncController::class, 'pullOne'])->whereNumber('moodleCourseId');
    Route::post('/pull', [CourseSyncController::class, 'pull']);
    Route::get('/{moodleCourseId}/diagnose-creation', [CourseSyncController::class, 'diagnoseCreation'])->whereNumber('moodleCourseId');

    Route::get('/', [CourseSyncController::class, 'index']);
    Route::get('/{course}', [CourseSyncController::class, 'show'])->whereNumber('course');
    Route::delete('/{course}', [CourseSyncController::class, 'destroy'])->whereNumber('course');
});

// Moodle setup check and a person's Moodle account (2026-11-25).
Route::get('/setup-check', [MoodleSetupController::class, 'check']);
// Moodle's Alternate login URL (2026-11-26), super admin.
Route::get('/login-page', [\App\Modules\MoodleSync\Controllers\MoodleLoginPageController::class, 'show']);
Route::put('/login-page', [\App\Modules\MoodleSync\Controllers\MoodleLoginPageController::class, 'update']);
// Moodle logout also signs out of the portal (2026-11-27), super admin.
Route::put('/login-page/logout-redirect', [\App\Modules\MoodleSync\Controllers\MoodleLoginPageController::class, 'updateLogoutRedirect']);
Route::get('/accounts', [MoodleSetupController::class, 'account']);
Route::post('/accounts/{userId}/link', [MoodleSetupController::class, 'link'])->whereNumber('userId');

Route::prefix('sso')->group(function () {
    Route::post('/launch', [SsoSyncController::class, 'launch']);
    // Admin and super admin "Open LMS" button (2026-11-27).
    Route::post('/admin-launch', [SsoSyncController::class, 'adminLaunch']);
});

Route::prefix('enrollments')->group(function () {
    // Literal routes before the {enrollmentId}/{moodleCourseId} wildcards.
    Route::get('/errors', [EnrollmentSyncController::class, 'errors']);
    Route::post('/push-all', [EnrollmentSyncController::class, 'pushAll']);

    /**
     * Enrollment Drift Check — ENROLLMENT_DRIFT.md. Its own sub-prefix so
     * "/drift" (a literal) is registered before the numeric
     * {enrollmentId}/{moodleCourseId} wildcards below, same reasoning as
     * the rest of this file.
     */
    Route::prefix('drift')->group(function () {
        Route::post('/check/{moodleCourseId}', [EnrollmentDriftController::class, 'checkCourse'])->whereNumber('moodleCourseId');
        Route::post('/scan', [EnrollmentDriftController::class, 'startScan']);
        Route::get('/scan', [EnrollmentDriftController::class, 'scanStatus']);
        Route::get('/summary', [EnrollmentDriftController::class, 'summary']);
        Route::get('/lms-only', [EnrollmentDriftController::class, 'lmsOnlyReport']);
        Route::post('/lms-only/match', [EnrollmentDriftController::class, 'lmsOnlyMatch']);
        Route::post('/{id}/re-enroll', [EnrollmentDriftController::class, 'reEnroll'])->whereNumber('id');
        Route::post('/{id}/unenrol', [EnrollmentDriftController::class, 'unenrol'])->whereNumber('id');
        Route::post('/{id}/dismiss', [EnrollmentDriftController::class, 'dismiss'])->whereNumber('id');
        Route::post('/{id}/reopen', [EnrollmentDriftController::class, 'reopen'])->whereNumber('id');

        Route::get('/', [EnrollmentDriftController::class, 'index']);
    });

    Route::post('/push/{enrollmentId}', [EnrollmentSyncController::class, 'push'])->whereNumber('enrollmentId');
    Route::post('/pull/{moodleCourseId}', [EnrollmentSyncController::class, 'pull'])->whereNumber('moodleCourseId');

    Route::get('/', [EnrollmentSyncController::class, 'index']);
});

/**
 * Lecturer-assignment sync — sandbox/tutor-moodle-sync/. Same shape as
 * "enrollments" above, minus a pull() action (portal-owned one direction
 * only — see LecturerAssignmentSyncController's own docblock).
 */
Route::prefix('lecturer-assignments')->group(function () {
    Route::get('/errors', [LecturerAssignmentSyncController::class, 'errors']);
    Route::post('/push/{offeringLecturerId}', [LecturerAssignmentSyncController::class, 'push'])->whereNumber('offeringLecturerId');

    Route::get('/', [LecturerAssignmentSyncController::class, 'index']);
});

/**
 * DEPRECATED (backend handoff, 2026-09-11) — a partial stub over the
 * same MoodleSyncAssessment entity as routes/api/assessments.php, which
 * is the complete, canonical surface (list/my/show/visibility/delete/
 * sync/ca-preview — this group only ever had list/course/upcoming/
 * pull/pull-all/sync-status, no /my, /{id}, /{id}/visibility, or
 * DELETE /{id}). Since 2026-09-26 the four missing routes exist here as aliases of
 * the canonical controller, so either prefix works.
 */
Route::prefix('assessments')->group(function () {
    // Literal routes before the {moodleCourseId} wildcard.
    Route::get('/sync-status', [AssessmentSyncController::class, 'syncStatus']);
    Route::get('/course/{courseOfferingId}', [AssessmentSyncController::class, 'byCourse'])->whereNumber('courseOfferingId');
    Route::get('/upcoming', [AssessmentSyncController::class, 'upcoming']);
    Route::post('/pull-all', [AssessmentSyncController::class, 'pullAll']);
    Route::post('/pull/{moodleCourseId}', [AssessmentSyncController::class, 'pull'])->whereNumber('moodleCourseId');

    // MISSING_BACKEND_APIS §2.13 (built 2026-09-26): the four routes the consolidated frontend asked for on this
    // prefix, served by the canonical AssessmentsController (same entity, same rules as /assessments/*).
    Route::get('/my', [\App\Modules\Assessments\Controllers\AssessmentsController::class, 'my']);
    Route::get('/{assessment}', [\App\Modules\Assessments\Controllers\AssessmentsController::class, 'show'])->whereNumber('assessment');
    Route::patch('/{assessment}/visibility', [\App\Modules\Assessments\Controllers\AssessmentsController::class, 'updateVisibility'])->whereNumber('assessment');
    Route::delete('/{assessment}', [\App\Modules\Assessments\Controllers\AssessmentsController::class, 'destroy'])->whereNumber('assessment');

    // The list gains isVisible / upcoming / page / limit (and semesterId) by delegating to the same controller.
    Route::get('/', [\App\Modules\Assessments\Controllers\AssessmentsController::class, 'index']);
});

Route::prefix('grades')->group(function () {
    Route::get('/student/{userId}', [GradeSyncController::class, 'byStudent'])->whereNumber('userId');
    Route::get('/course/{courseOfferingId}', [GradeSyncController::class, 'byCourse'])->whereNumber('courseOfferingId');
    Route::get('/my', [GradeSyncController::class, 'my']);
    Route::post('/pull-all', [GradeSyncController::class, 'pullAll']);
    Route::post('/pull/{moodleCourseId}', [GradeSyncController::class, 'pull'])->whereNumber('moodleCourseId');

    Route::get('/', [GradeSyncController::class, 'index']);
});

Route::prefix('calendar')->group(function () {
    Route::get('/course/{courseOfferingId}', [CalendarSyncController::class, 'byCourse'])->whereNumber('courseOfferingId');
    Route::get('/upcoming', [CalendarSyncController::class, 'upcoming']);
    Route::post('/pull/{moodleCourseId}', [CalendarSyncController::class, 'pullOne'])->whereNumber('moodleCourseId');
    Route::post('/pull', [CalendarSyncController::class, 'pull']);

    Route::get('/', [CalendarSyncController::class, 'index']);
    Route::get('/{calendar}', [CalendarSyncController::class, 'show'])->whereNumber('calendar');
});
