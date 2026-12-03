<?php

use App\Modules\Admission\Controllers\AdmissionConfigCatalogController;
use App\Modules\Admission\Controllers\AdmissionController;
use App\Modules\Admission\Controllers\AdmissionCycleController;
use App\Modules\Admission\Controllers\AdmissionFormFieldController;
use App\Modules\Admission\Controllers\AdmissionSequenceRuleController;
use App\Modules\Admission\Controllers\AdmissionStepController;
use App\Modules\Admission\Controllers\ApplicationController;
use Illuminate\Support\Facades\Route;

// Public — "Track application status | Public".
Route::get('/applications/track/{applicationNumber}', [ApplicationController::class, 'track']);

Route::middleware('auth:api')->group(function () {
    // Direct-entry and transfer verification (2026-11-28), admin.
    Route::prefix('entry-verifications')->group(function () {
        Route::get('/', [\App\Modules\Admission\Controllers\EntryVerificationController::class, 'index']);
        Route::post('/{choiceId}/approve', [\App\Modules\Admission\Controllers\EntryVerificationController::class, 'approve'])->whereNumber('choiceId');
        Route::post('/{choiceId}/change-to-utme', [\App\Modules\Admission\Controllers\EntryVerificationController::class, 'changeToUtme'])->whereNumber('choiceId');
        Route::post('/{choiceId}/reject', [\App\Modules\Admission\Controllers\EntryVerificationController::class, 'reject'])->whereNumber('choiceId');
    });

    Route::prefix('applications')->group(function () {
        // Literal routes must be registered before the {application} wildcard.
        Route::get('/my', [ApplicationController::class, 'my']);
        Route::post('/bulk-review', [ApplicationController::class, 'bulkReview']);

        Route::get('/', [ApplicationController::class, 'index']);
        Route::post('/', [ApplicationController::class, 'store']);
        Route::get('/{application}', [ApplicationController::class, 'show'])->whereNumber('application');
        Route::patch('/{application}', [ApplicationController::class, 'update'])->whereNumber('application');
        Route::patch('/{application}/review', [ApplicationController::class, 'review'])->whereNumber('application');
        Route::post('/{application}/email', [ApplicationController::class, 'email'])->whereNumber('application');
        Route::get('/{application}/emails', [ApplicationController::class, 'emails'])->whereNumber('application');

        Route::get('/{applicationId}/documents', [ApplicationController::class, 'documents'])->whereNumber('applicationId');
        Route::post('/{applicationId}/documents', [ApplicationController::class, 'addDocument'])->whereNumber('applicationId');
        Route::patch('/{applicationId}/documents/{docId}', [ApplicationController::class, 'replaceDocument'])
            ->whereNumber('applicationId')->whereNumber('docId');
        Route::delete('/{applicationId}/documents/{docId}', [ApplicationController::class, 'destroyDocument'])
            ->whereNumber('applicationId')->whereNumber('docId');
        // Previously missing entirely — ApplicationDocument had no way to
        // actually fetch the file's bytes, only metadata. Named so
        // ApplicationService::urlFor() can build an absolute URL to it.
        Route::get('/{applicationId}/documents/{docId}/download', [ApplicationController::class, 'downloadDocument'])
            ->whereNumber('applicationId')->whereNumber('docId')->name('admissions.applications.documents.download');
    });

    Route::prefix('cycles')->group(function () {
        // Literal routes before the {cycle} wildcard.
        Route::delete('/requirements/{requirement}', [AdmissionCycleController::class, 'requirementsDestroy'])->whereNumber('requirement');

        Route::get('/', [AdmissionCycleController::class, 'index']);
        Route::post('/', [AdmissionCycleController::class, 'store']);
        Route::get('/{cycle}', [AdmissionCycleController::class, 'show'])->whereNumber('cycle');
        Route::patch('/{cycle}', [AdmissionCycleController::class, 'update'])->whereNumber('cycle');
        Route::patch('/{cycle}/status', [AdmissionCycleController::class, 'updateStatus'])->whereNumber('cycle');
        Route::delete('/{cycle}', [AdmissionCycleController::class, 'destroy'])->whereNumber('cycle');

        Route::get('/{cycleId}/requirements', [AdmissionCycleController::class, 'requirementsIndex'])->whereNumber('cycleId');
        Route::post('/{cycle}/requirements', [AdmissionCycleController::class, 'requirementsStore'])->whereNumber('cycle');
    });

    // Dynamic Admission — sandbox/dynamic-admission/API_CONTRACTS.md §1.
    // Registered before config/steps below since Laravel matches routes
    // in registration order and these are all literal prefixes anyway.
    Route::prefix('config')->group(function () {
        Route::get('/system-fields', [AdmissionConfigCatalogController::class, 'systemFields']);
        Route::get('/stage-types', [AdmissionConfigCatalogController::class, 'stageTypes']);
        Route::get('/option-sources/{source}', [AdmissionConfigCatalogController::class, 'optionSources']);
    });

    // A24 — Dynamic, Major-Program-Scoped Sequence Rules.
    Route::prefix('config/sequence-rules')->group(function () {
        Route::get('/', [AdmissionSequenceRuleController::class, 'index']);
        Route::patch('/', [AdmissionSequenceRuleController::class, 'update']);
        Route::delete('/{setting}', [AdmissionSequenceRuleController::class, 'destroy'])->whereNumber('setting');
    });

    Route::prefix('config/steps')->group(function () {
        // Literal routes before the {step} wildcard.
        Route::patch('/reorder', [AdmissionStepController::class, 'reorder']);
        Route::get('/effective', [AdmissionStepController::class, 'effective']);

        Route::get('/', [AdmissionStepController::class, 'index']);
        Route::post('/', [AdmissionStepController::class, 'store']);
        Route::patch('/{step}', [AdmissionStepController::class, 'update'])->whereNumber('step');
        Route::delete('/{step}', [AdmissionStepController::class, 'destroy'])->whereNumber('step');

        Route::get('/{step}/fields', [AdmissionFormFieldController::class, 'index'])->whereNumber('step');
        Route::post('/{step}/fields', [AdmissionFormFieldController::class, 'store'])->whereNumber('step');
        Route::patch('/{step}/fields/{field}', [AdmissionFormFieldController::class, 'update'])->whereNumber('step')->whereNumber('field');
        Route::delete('/{step}/fields/{field}', [AdmissionFormFieldController::class, 'destroy'])->whereNumber('step')->whereNumber('field');
    });

    Route::post('/bulk', [AdmissionController::class, 'bulkStore']);
    Route::get('/my', [AdmissionController::class, 'my']);
    Route::get('/', [AdmissionController::class, 'index']);
    Route::post('/', [AdmissionController::class, 'store']);
    Route::get('/{admission}', [AdmissionController::class, 'show'])->whereNumber('admission');
    Route::patch('/{admission}/accept', [AdmissionController::class, 'accept'])->whereNumber('admission');
    Route::patch('/{admission}/decline', [AdmissionController::class, 'decline'])->whereNumber('admission');
});
