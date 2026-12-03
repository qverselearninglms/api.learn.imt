<?php

namespace App\Models\Payment;

use App\Models\ApiModel;

/** One payments:reconcile-pending run (2026-10-13) — see its migration. */
class PaymentReconcileRun extends ApiModel
{
    protected $table = 'payment_reconcile_runs';

    public $timestamps = false;

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'window_from' => 'datetime',
    ];
}
