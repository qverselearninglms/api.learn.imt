<?php

namespace App\Modules\ExamClearance\Models;

use App\Models\Academic\Semester;
use App\Models\ApiModel;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An admin's "let this student sit the exams anyway" for one semester
 * (docs/two-phase-progression/README.md "Exam clearance"). Soft-deleted when
 * cleared so the history stays; at most one live row per (student, semester),
 * enforced by the migration's active_flag unique index.
 */
class ExamClearanceOverride extends ApiModel
{
    use SoftDeletes;

    protected $table = 'exam_clearance_overrides';

    protected $guarded = ['id', 'active_flag'];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
