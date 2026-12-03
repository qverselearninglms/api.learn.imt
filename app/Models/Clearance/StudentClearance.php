<?php

namespace App\Models\Clearance;

use App\Models\ApiModel;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentClearance extends ApiModel
{
    protected $table = 'student_clearances';

    protected $casts = [
        'approved_at' => 'datetime',
        'requested_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function clearanceType(): BelongsTo
    {
        return $this->belongsTo(ClearanceType::class);
    }
}
