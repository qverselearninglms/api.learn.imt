<?php

namespace App\Models\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dynamic Admission, SCHEMA_CHANGES.md §5. Stored state only for CONTENT
 * (acknowledgedAt) and DOCUMENT_UPLOAD (documents[]) stages — every other
 * type's status is derived on read from existing records (program choice,
 * invoices, application, admission offer), never written here.
 */
class AdmissionStageProgress extends ApiModel
{
    protected $table = 'admission_stage_progress';

    protected $casts = [
        'data' => 'array',
        'completed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'session_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(AdmissionStepDefinition::class, 'step_id');
    }
}
