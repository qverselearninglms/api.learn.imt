<?php

namespace App\Models\Document;

use App\Models\ApiModel;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentDocument extends ApiModel
{
    protected $table = 'student_documents';

    /**
     * Added 2026-09-22 — needed by DocumentController::index()'s new
     * Major-Program Scoping filter (whereHas('student.program', ...));
     * this model previously declared no relations at all despite
     * student_id being used as a plain foreign key everywhere else in
     * this module.
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}

