<?php

namespace App\Models\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdmissionCycle extends ApiModel
{
    protected $table = 'admission_cycles';

    protected $casts = [
        'application_start_date' => 'datetime',
        'application_end_date' => 'datetime',
        'late_application_allowed' => 'boolean',
        'late_application_fee' => 'decimal:2',
        'require_documents' => 'boolean',
        'required_documents' => 'array',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'session_id');
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(AdmissionCycleRequirement::class);
    }
}
