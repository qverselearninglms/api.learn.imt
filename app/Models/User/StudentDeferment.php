<?php

namespace App\Models\User;

use App\Models\Academic\AcademicSession;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request to defer admission to a later academic year (2026-12-03). */
class StudentDeferment extends ApiModel
{
    protected $table = 'student_deferments';

    protected $casts = [
        'decided_at' => 'datetime',
        'dropped_enrollment_ids' => 'array',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function fromSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'from_session_id');
    }

    public function targetSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'target_session_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Supporting documents (2026-12-03). */
    public function documents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(StudentDefermentDocument::class, 'deferment_id');
    }
}
