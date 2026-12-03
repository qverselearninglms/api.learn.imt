<?php

use App\Modules\Clearance\Controllers\ClearanceController;
use App\Modules\Clearance\Controllers\ClearanceTypeController;
use Illuminate\Support\Facades\Route;

Route::prefix('types')->group(function () {
    Route::get('/', [ClearanceTypeController::class, 'index']);
    Route::post('/', [ClearanceTypeController::class, 'store']);
    Route::patch('/{clearanceType}', [ClearanceTypeController::class, 'update'])->whereNumber('clearanceType');
    Route::delete('/{clearanceType}', [ClearanceTypeController::class, 'destroy'])->whereNumber('clearanceType');
});

// Literal routes before the {clearance} wildcard.
Route::get('/student/{studentId}/status', [ClearanceController::class, 'status'])->whereNumber('studentId');
Route::post('/student/{studentId}/request-all', [ClearanceController::class, 'requestAll'])->whereNumber('studentId');
Route::get('/student/{studentId}', [ClearanceController::class, 'byStudent'])->whereNumber('studentId');

Route::get('/', [ClearanceController::class, 'index']);
Route::post('/', [ClearanceController::class, 'store']);
Route::get('/{clearance}', [ClearanceController::class, 'show'])->whereNumber('clearance');
Route::patch('/{clearance}/approve', [ClearanceController::class, 'approve'])->whereNumber('clearance');
Route::patch('/{clearance}/reject', [ClearanceController::class, 'reject'])->whereNumber('clearance');
