<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FeeType extends ApiModel
{
    protected $table = 'fee_types';

    protected $casts = [
        'is_recurring' => 'boolean',
        'is_active' => 'boolean',
        'is_mandatory' => 'boolean',
        'allow_installments' => 'boolean',
        'default_due_date' => 'datetime',
    ];

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'session_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }
}
