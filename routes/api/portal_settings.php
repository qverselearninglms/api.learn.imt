<?php

use App\Modules\Configuration\Controllers\FeatureFlagController;
use App\Modules\Configuration\Controllers\FeatureRegistryController;
use Illuminate\Support\Facades\Route;

Route::prefix('registry')->group(function () {
    Route::get('/', [FeatureRegistryController::class, 'index']);
    Route::post('/', [FeatureRegistryController::class, 'store']);
    Route::delete('/{key}', [FeatureRegistryController::class, 'destroy']);
});

Route::prefix('features')->group(function () {
    Route::get('/', [FeatureFlagController::class, 'index']);
    Route::post('/', [FeatureFlagController::class, 'update']);
});
