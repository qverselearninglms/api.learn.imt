<?php

use App\Modules\Audit\Controllers\AuditLogController;
use Illuminate\Support\Facades\Route;

Route::prefix('logs')->group(function () {
    // Literal routes before the {log} wildcard.
    // A48 (2026-09-25, found live) — documented (and expected) at
    // GET /audit/logs/stats, but was actually registered at the
    // top-level GET /audit/stats, so the documented path 404'd. Moved
    // here; nothing else referenced the old top-level path.
    Route::get('/stats', [AuditLogController::class, 'stats']);
    Route::get('/user/{userId}', [AuditLogController::class, 'byUser'])->whereNumber('userId');
    Route::get('/entity/{entityType}/{entityId}', [AuditLogController::class, 'byEntity'])->whereNumber('entityId');

    Route::get('/', [AuditLogController::class, 'index']);
    Route::get('/{log}', [AuditLogController::class, 'show'])->whereNumber('log');
});

// Student problems (2026-11-19): failed requests by students and applicants.
Route::prefix('problems')->group(function () {
    Route::get('/summary', [\App\Modules\Audit\Controllers\UserProblemController::class, 'summary']);
    Route::get('/', [\App\Modules\Audit\Controllers\UserProblemController::class, 'index']);
    Route::post('/{id}/escalate', [\App\Modules\Audit\Controllers\UserProblemController::class, 'escalate'])->whereNumber('id');
    Route::post('/{id}/resolve', [\App\Modules\Audit\Controllers\UserProblemController::class, 'resolve'])->whereNumber('id');
    Route::post('/{id}/reopen', [\App\Modules\Audit\Controllers\UserProblemController::class, 'reopen'])->whereNumber('id');
});
