<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends ApiModel
{
    protected $table = 'payment_transactions';
    public $timestamps = false;

    protected $casts = [
        'processed_at' => 'datetime',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
