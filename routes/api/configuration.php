<?php

use App\Modules\Configuration\Controllers\SettingController;
use App\Modules\Configuration\Controllers\SystemLogController;
use Illuminate\Support\Facades\Route;

// super_admin-only, enforced inside the controller itself (SystemLogController::requireSuperAdmin()).
Route::get('/logs', [SystemLogController::class, 'index']);
Route::get('/scheduled-jobs', [SystemLogController::class, 'scheduledJobs']);

Route::prefix('settings')->group(function () {
    Route::get('/key/{key}', [SettingController::class, 'showByKey']);

    Route::get('/', [SettingController::class, 'index']);
    Route::post('/', [SettingController::class, 'store']);
    Route::get('/{setting}', [SettingController::class, 'show'])->whereNumber('setting');
    Route::patch('/{setting}', [SettingController::class, 'update'])->whereNumber('setting');
    Route::delete('/{setting}', [SettingController::class, 'destroy'])->whereNumber('setting');
});
