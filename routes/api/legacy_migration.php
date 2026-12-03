<?php

use App\Modules\LegacyMigration\Controllers\LegacyMigrationController;
use Illuminate\Support\Facades\Route;

/*
 * /api/v1/system/legacy-migration (auth:api + prefix in routes/api.php).
 * super_admin only, enforced in the controller.
 * Contract: docs/legacy-migration/API_CONTRACT.md
 */
Route::get('/overview', [LegacyMigrationController::class, 'overview']);
Route::post('/runs', [LegacyMigrationController::class, 'startRun']);
Route::post('/runs/selected', [LegacyMigrationController::class, 'startSelectedRun']);
Route::get('/runs', [LegacyMigrationController::class, 'listRuns']);
Route::get('/runs/{id}', [LegacyMigrationController::class, 'showRun'])->whereNumber('id');
Route::post('/runs/{id}/cancel', [LegacyMigrationController::class, 'cancelRun'])->whereNumber('id');
Route::get('/runs/{id}/revert-preview', [LegacyMigrationController::class, 'revertPreview'])->whereNumber('id');
Route::post('/runs/{id}/revert', [LegacyMigrationController::class, 'revertRun'])->whereNumber('id');
Route::get('/issues', [LegacyMigrationController::class, 'issues']);
Route::post('/issues/{id}/resolve', [LegacyMigrationController::class, 'resolveIssue'])->whereNumber('id');
Route::post('/issues/{id}/actions/{key}', [LegacyMigrationController::class, 'issueAction'])->whereNumber('id')->whereIn('key', ['GIVE_LMS_ACCOUNT', 'DELETE_ACCOUNT', 'IMPORT_PERSON', 'LEAVE_OUT', 'RESTORE_PASSWORD']);
Route::get('/lookup', [LegacyMigrationController::class, 'lookup']);
Route::get('/schema-compare', [LegacyMigrationController::class, 'schemaCompare']);
Route::get('/payments/summary', [LegacyMigrationController::class, 'paymentsSummary']);
// Every archived Credo payment, and crediting one to a person (2026-11-29).
Route::get('/payments', [LegacyMigrationController::class, 'credoPayments']);
Route::get('/payments/person', [LegacyMigrationController::class, 'credoPerson']);
Route::post('/payments/{id}/credit', [LegacyMigrationController::class, 'creditCredoPayment'])->whereNumber('id');
Route::post('/payments/{id}/query', [LegacyMigrationController::class, 'queryCredoPayment'])->whereNumber('id');
Route::post('/payments/remove-duplicates', [LegacyMigrationController::class, 'removeDuplicateCredoPayments']);
Route::post('/links/unlink', [LegacyMigrationController::class, 'unlinkLegacyRow']);
Route::get('/history-repair', [LegacyMigrationController::class, 'historyRepairPreview']);
Route::post('/history-repair', [LegacyMigrationController::class, 'historyRepairApply']);
Route::post('/accounts/merge', [LegacyMigrationController::class, 'mergeAccounts']);
Route::get('/application-forms', [LegacyMigrationController::class, 'applicationFormsPreview']);
Route::post('/application-forms', [LegacyMigrationController::class, 'applicationFormsApply']);

// Old portal reconcile (2026-11-26): admins and super admins (checked in the controller).
Route::get('/reconcile', [\App\Modules\LegacyMigration\Controllers\OldPortalReconcileController::class, 'index']);
Route::post('/reconcile/apply', [\App\Modules\LegacyMigration\Controllers\OldPortalReconcileController::class, 'apply']);
Route::post('/reconcile/fill-old-reg-numbers', [\App\Modules\LegacyMigration\Controllers\OldPortalReconcileController::class, 'fillOldRegNumbers']);
Route::post('/reconcile/rebuild-history', [\App\Modules\LegacyMigration\Controllers\OldPortalReconcileController::class, 'rebuildHistory']);
