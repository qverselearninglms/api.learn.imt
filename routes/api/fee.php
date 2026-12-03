<?php

use App\Modules\Fee\Controllers\FeeTypeController;
use App\Modules\Fee\Controllers\InvoiceController;
use App\Modules\Fee\Controllers\PaymentController;
use App\Modules\Fee\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

// Public — Credo calls this directly with no portal JWT; signature-verified in-controller instead.
Route::post('/payments/webhook', [PaymentController::class, 'webhook'])
    ->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class.':api')->middleware('throttle:payment-webhooks');

// Payment routing (proposal, 2026-09-29) §8 — the per-gateway webhook URL
// each PaymentGateway row reports as its own webhookUrl. Public, same
// reasoning as the generic route above (signature-verified in-controller).
Route::post('/payments/webhook/{gatewayId}', [PaymentController::class, 'webhookForGateway'])->whereNumber('gatewayId')
    ->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class.':api')->middleware('throttle:payment-webhooks');

// Public — the payer's browser lands here straight from Credo's checkout
// (no portal JWT available at that point either); verifies server-side
// against Credo itself (never trusts the redirect alone), then forwards
// the browser to wherever the payment was actually started from.
Route::get('/payments/callback/{reference}', [PaymentController::class, 'callback'])->name('payments.callback')
    ->middleware('throttle:payment-callback');

Route::middleware('auth:api')->group(function () {
    Route::prefix('gateway')->group(function () {
        Route::get('/', [PaymentController::class, 'activeGateway']);
        Route::patch('/', [PaymentController::class, 'updateActiveGateway']);
    });

    Route::prefix('types')->group(function () {
        // Literal routes before the {feeType} wildcard.
        Route::get('/', [FeeTypeController::class, 'index']);
        Route::post('/', [FeeTypeController::class, 'store']);
        Route::get('/eligible-count', [FeeTypeController::class, 'eligibleCount']);
        Route::get('/{feeType}', [FeeTypeController::class, 'show'])->whereNumber('feeType');
        Route::patch('/{feeType}', [FeeTypeController::class, 'update'])->whereNumber('feeType');
        Route::post('/{feeType}/activate', [FeeTypeController::class, 'activate'])->whereNumber('feeType');
        Route::post('/{feeType}/deactivate', [FeeTypeController::class, 'deactivate'])->whereNumber('feeType');
        Route::get('/{feeType}/generation-status', [FeeTypeController::class, 'generationStatus'])->whereNumber('feeType');
        // Move a fee type's invoices and payments to another (2026-11-28), e.g. before deleting it.
        Route::get('/{feeType}/transfer-preview', [FeeTypeController::class, 'transferPreview'])->whereNumber('feeType');
        Route::post('/{feeType}/transfer', [FeeTypeController::class, 'transfer'])->whereNumber('feeType');
        Route::delete('/{feeType}', [FeeTypeController::class, 'destroy'])->whereNumber('feeType');
    });

    Route::prefix('invoices')->group(function () {
        Route::get('/my', [InvoiceController::class, 'my']);
        Route::get('/overdue', [InvoiceController::class, 'overdue']);
        Route::post('/resolve', [InvoiceController::class, 'resolve']);
        Route::get('/student/{studentId}', [InvoiceController::class, 'byStudent'])->whereNumber('studentId');

        Route::get('/', [InvoiceController::class, 'index']);
        Route::get('/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice');
        Route::post('/{invoice}/waive', [InvoiceController::class, 'waive'])->whereNumber('invoice');
        Route::post('/{invoice}/cancel', [InvoiceController::class, 'cancel'])->whereNumber('invoice');
    });

    Route::prefix('payments')->group(function () {
        Route::get('/', [PaymentController::class, 'index']);
        // Purpose-built admission-flow wrappers (Student Admission Progress §4)
        // before the generic /initiate + the {payment} wildcard.
        // `idempotent`: a retried request with the same Idempotency-Key replays the first response (2026-10-10).
        Route::post('/application/initiate', [PaymentController::class, 'initiateApplication'])->middleware('idempotent');
        Route::post('/acceptance/initiate', [PaymentController::class, 'initiateAcceptance'])->middleware('idempotent');
        Route::post('/tuition/initiate', [PaymentController::class, 'initiateTuition'])->middleware('idempotent');
        Route::post('/initiate', [PaymentController::class, 'initiate'])->middleware('idempotent');
        Route::post('/verify/{reference}', [PaymentController::class, 'verify']);
        // Stored status, no gateway call — polled by the frontend after checkout (2026-10-10).
        Route::get('/{reference}/status', [PaymentController::class, 'status']);
        Route::post('/{reference}/otp/authenticate', [PaymentController::class, 'authenticateOtp']);
        Route::post('/{reference}/otp/resend', [PaymentController::class, 'resendOtp']);
        Route::get('/invoice/{invoiceId}', [PaymentController::class, 'byInvoice'])->whereNumber('invoiceId');

        Route::get('/{payment}', [PaymentController::class, 'show'])->whereNumber('payment');
        Route::get('/{payment}/gateway-logs', [PaymentController::class, 'gatewayLogs'])->whereNumber('payment');
    });

    // Payment checks (super admin, 2026-11-18): test payments and gateway look-ups.
    Route::prefix('payment-checks')->group(function () {
        Route::get('/summary', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'summary']);
        // Unassigned payments (2026-12-03): Credo receipts that belong to no account yet.
        Route::get('/unassigned', [\App\Modules\Fee\Controllers\UnassignedPaymentController::class, 'index']);
        Route::post('/unassigned/from-credo-export', [\App\Modules\Fee\Controllers\UnassignedPaymentController::class, 'hold']);
        Route::get('/unassigned/{id}/options', [\App\Modules\Fee\Controllers\UnassignedPaymentController::class, 'options'])->whereNumber('id');
        Route::post('/unassigned/{id}/assign', [\App\Modules\Fee\Controllers\UnassignedPaymentController::class, 'assign'])->whereNumber('id');
        Route::get('/', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'index']);
        Route::post('/check-batch', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'checkBatch']);
        Route::post('/recheck-unmatched', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'recheckUnmatched']);
        Route::get('/credo-status', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'credoStatus']);
        // Credo export audit (2026-11-25): Credo's transactions export against the portal's payments.
        Route::get('/credo-export', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'credoExport']);
        Route::post('/credo-export', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'uploadCredoExport']);
        Route::post('/credo-export/add', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'addFromCredoExport']);
        Route::post('/credo-export/skip', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'skipCredoExport']);
        Route::post('/credo-export/reopen-rows', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'reopenCredoRows']);
        Route::post('/credo-export/keep', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'keepNotOnCredo']);
        Route::post('/credo-export/reopen-payments', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'reopenNotOnCredo']);
        Route::post('/credo-export/delete', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'deleteNotOnCredo']);
        Route::get('/old-log', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'oldLog']);
        Route::post('/old-log', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'uploadOldLog']);
        Route::post('/old-log/decisions', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'decideOldLog']);
        Route::post('/old-log/payments/{payment}/undo', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'undoOldLog'])->whereNumber('payment');
        // 2026-11-25: what this tool applied, and undoing several at once.
        Route::get('/old-log/applied', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'appliedOldLog']);
        Route::post('/old-log/undo', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'undoManyOldLog']);
        Route::post('/old-log/{upload}/apply', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'applyOldLog'])->whereNumber('upload');
        Route::post('/delete-test', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'destroyAllTest']);
        Route::post('/{payment}/check', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'check'])->whereNumber('payment');
        Route::post('/{payment}/reference', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'setReference'])->whereNumber('payment');
        Route::post('/{payment}/confirm', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'confirm'])->whereNumber('payment');
        Route::post('/{payment}/unconfirm', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'unconfirm'])->whereNumber('payment');
        Route::post('/{payment}/session', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'setSession'])->whereNumber('payment');
        Route::post('/{payment}/move', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'move'])->whereNumber('payment');
        Route::post('/{payment}/reduce', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'reduce'])->whereNumber('payment');
        // 2026-11-26: delete any payment (super admin), with a reason; its invoice is recalculated.
        Route::post('/{payment}/delete', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'destroyPayment'])->whereNumber('payment');
        Route::delete('/{payment}', [\App\Modules\Fee\Controllers\PaymentCheckController::class, 'destroyTest'])->whereNumber('payment');
    });

    Route::prefix('reports')->group(function () {
        Route::get('/summary', [ReportController::class, 'summary']);
        Route::get('/outstanding', [ReportController::class, 'outstanding']);
        Route::get('/collections-trend', [ReportController::class, 'collectionsTrend']);
        // 2026-11-25: payments by fee category, with each payment's gateway reference and Service ID; ?format=csv to download.
        Route::get('/payments-by-category', [ReportController::class, 'paymentsByCategory']);
    });
});
