<?php

namespace App\Models\User;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One entry in the readmission register (2026-12-03). */
class StudentReadmission extends ApiModel
{
    protected $table = 'student_readmissions';

    protected $casts = [
        'approval_date' => 'date',
        'standing_created' => 'boolean',
        'reactivated_login' => 'boolean',
        'previous_standing' => 'array',
        'reversed_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function resumeSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'resume_session_id');
    }

    public function resumeLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'resume_level_id');
    }

    public function previousLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'previous_level_id');
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
