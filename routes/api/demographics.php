<?php

use App\Modules\Demographics\Controllers\CountryController;
use App\Modules\Demographics\Controllers\LocalGovernmentController;
use App\Modules\Demographics\Controllers\StateController;
use Illuminate\Support\Facades\Route;

Route::prefix('countries')->group(function () {
    Route::get('/', [CountryController::class, 'index']);
    Route::post('/', [CountryController::class, 'store']);
    Route::get('/{country}', [CountryController::class, 'show'])->whereNumber('country');
    Route::patch('/{country}', [CountryController::class, 'update'])->whereNumber('country');
    Route::delete('/{country}', [CountryController::class, 'destroy'])->whereNumber('country');
});

Route::prefix('states')->group(function () {
    Route::get('/', [StateController::class, 'index']);
    Route::post('/', [StateController::class, 'store']);
    Route::get('/{state}', [StateController::class, 'show'])->whereNumber('state');
    Route::patch('/{state}', [StateController::class, 'update'])->whereNumber('state');
    Route::delete('/{state}', [StateController::class, 'destroy'])->whereNumber('state');
});

Route::prefix('local-governments')->group(function () {
    Route::get('/', [LocalGovernmentController::class, 'index']);
    Route::post('/', [LocalGovernmentController::class, 'store']);
    Route::get('/{localGovernment}', [LocalGovernmentController::class, 'show'])->whereNumber('localGovernment');
    Route::patch('/{localGovernment}', [LocalGovernmentController::class, 'update'])->whereNumber('localGovernment');
    Route::delete('/{localGovernment}', [LocalGovernmentController::class, 'destroy'])->whereNumber('localGovernment');
});
