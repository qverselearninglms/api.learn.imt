<?php

use App\Modules\Fee\Controllers\GatewayAssignmentController;
use App\Modules\Fee\Controllers\PaymentGatewayController;
use App\Modules\Fee\Controllers\SettlementAccountController;
use App\Modules\Fee\Controllers\SplitRuleController;
use Illuminate\Support\Facades\Route;

// Payment routing (proposal, 2026-09-29) — a top-level /payments prefix,
// distinct from the existing /fees/payments/* group (fee.php). Every
// route here needs auth:api.
Route::middleware('auth:api')->group(function () {
    Route::get('/gateway-providers', [PaymentGatewayController::class, 'providers']);

    Route::get('/gateways', [PaymentGatewayController::class, 'index']);
    Route::post('/gateways', [PaymentGatewayController::class, 'store']);
    Route::patch('/gateways/{gateway}', [PaymentGatewayController::class, 'update'])->whereNumber('gateway');
    Route::delete('/gateways/{gateway}', [PaymentGatewayController::class, 'destroy'])->whereNumber('gateway');
    Route::post('/gateways/{gateway}/test', [PaymentGatewayController::class, 'test'])->whereNumber('gateway')->middleware('throttle:6,1');

    Route::get('/gateway-assignments', [GatewayAssignmentController::class, 'index']);
    Route::get('/gateway-assignments/history', [GatewayAssignmentController::class, 'history']);
    // /default must be registered before the {majorProgramId} wildcard.
    Route::put('/gateway-assignments/default', [GatewayAssignmentController::class, 'setDefault']);
    Route::put('/gateway-assignments/{majorProgramId}', [GatewayAssignmentController::class, 'setAssignment'])->whereNumber('majorProgramId');

    Route::get('/banks', [SettlementAccountController::class, 'banks']);
    Route::post('/settlement-accounts/resolve', [SettlementAccountController::class, 'resolve'])->middleware('throttle:10,1');
    Route::get('/settlement-accounts', [SettlementAccountController::class, 'index']);
    Route::post('/settlement-accounts', [SettlementAccountController::class, 'store']);
    Route::patch('/settlement-accounts/{settlementAccount}', [SettlementAccountController::class, 'update'])->whereNumber('settlementAccount');
    Route::delete('/settlement-accounts/{settlementAccount}', [SettlementAccountController::class, 'destroy'])->whereNumber('settlementAccount');
    // Q-PR-7, closed 2026-10-04: "yes, a manual retry action is needed."
    Route::post('/settlement-accounts/{settlementAccount}/retry-provisioning', [SettlementAccountController::class, 'retryProvisioning'])->whereNumber('settlementAccount');

    Route::get('/split-rules', [SplitRuleController::class, 'index']);
    Route::put('/split-rules', [SplitRuleController::class, 'upsert']);
    Route::delete('/split-rules/{splitRule}', [SplitRuleController::class, 'destroy'])->whereNumber('splitRule');
});
