<?php

use App\Modules\Academic\Controllers\AcademicUnitController;
use App\Modules\Academic\Controllers\AcademicUnitTypeController;
use Illuminate\Support\Facades\Route;

Route::prefix('unit-types')->group(function () {
    Route::get('/', [AcademicUnitTypeController::class, 'index']);
    Route::post('/', [AcademicUnitTypeController::class, 'store']);
});

Route::prefix('units')->group(function () {
    Route::get('/', [AcademicUnitController::class, 'index']);
    Route::post('/', [AcademicUnitController::class, 'store']);
    Route::get('/{unit}', [AcademicUnitController::class, 'show'])->whereNumber('unit');
    Route::patch('/{unit}', [AcademicUnitController::class, 'update'])->whereNumber('unit');
    Route::delete('/{unit}', [AcademicUnitController::class, 'destroy'])->whereNumber('unit');
});
