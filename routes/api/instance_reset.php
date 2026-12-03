<?php

use App\Modules\InstanceReset\Controllers\InstanceResetController;
use Illuminate\Support\Facades\Route;

/**
 * Instance reset (proposal, 2026-10-05) — API_CONTRACTS.md §1. Base path
 * /api/v1/system/instance-reset (wrapped in auth:api + the prefix by
 * api.php, same pattern as every other routes/api/*.php file).
 * super_admin only (enforced in the controller itself, not route
 * middleware, so every route gets the exact {message, code: "FORBIDDEN"}
 * shape §1.1 specifies rather than a generic 403). Reads (status/groups/
 * runs) always work, whatever the env flag or lock say; actions
 * (preview/runs/lock) are refused while disabled or locked — enforced in
 * InstanceResetService, not here.
 */
Route::get('/status', [InstanceResetController::class, 'status']);
Route::get('/groups', [InstanceResetController::class, 'groups']);
Route::post('/preview', [InstanceResetController::class, 'preview']);
Route::post('/runs', [InstanceResetController::class, 'createRun']);
Route::get('/runs', [InstanceResetController::class, 'listRuns']);
Route::get('/runs/{id}', [InstanceResetController::class, 'showRun'])->whereNumber('id');
Route::post('/lock', [InstanceResetController::class, 'lock']);
