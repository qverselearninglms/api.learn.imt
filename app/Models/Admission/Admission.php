<?php

namespace App\Models\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Cohort;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\ApiModel;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Admission extends ApiModel
{
    protected $table = 'admissions';

    protected $casts = [
        'admission_date' => 'datetime',
        'expiry_date' => 'datetime',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(AdmissionApplication::class, 'application_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    /** Program Structure Depth, README.md §4.B — set instead of level/session for CERTIFICATE programs. */
    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'session_id');
    }

    public function student(): HasOne
    {
        return $this->hasOne(Student::class);
    }
}
