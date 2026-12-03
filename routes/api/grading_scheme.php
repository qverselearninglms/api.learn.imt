<?php

use App\Modules\Result\Controllers\GradingSchemeController;
use Illuminate\Support\Facades\Route;

Route::get('/', [GradingSchemeController::class, 'index']);
Route::post('/', [GradingSchemeController::class, 'store']);
Route::post('/{scheme}/scales', [GradingSchemeController::class, 'storeScale'])->whereNumber('scheme');
