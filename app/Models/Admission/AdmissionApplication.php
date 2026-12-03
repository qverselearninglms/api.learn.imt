<?php

namespace App\Models\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Program;
use App\Models\ApiModel;
use App\Models\Document\ApplicationDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AdmissionApplication extends ApiModel
{
    protected $table = 'admission_applications';

    protected $casts = [
        'date_of_birth' => 'datetime',
        'has_disability' => 'boolean',
        'has_sponsor' => 'boolean',
        'is_next_of_kin_primary_contact' => 'boolean',
        'awaiting_result' => 'boolean',
        'agreed_to_terms' => 'boolean',
        'reviewed_at' => 'datetime',
        'custom_fields' => 'array',
        'answers' => 'array',
        'form_snapshot' => 'array',
        'previous_submissions' => 'array',
        'resubmitted_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'session_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function secondChoiceProgram(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'second_choice_program_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicationDocument::class, 'application_id');
    }

    public function academicRecords(): HasMany
    {
        return $this->hasMany(ApplicationAcademicRecord::class, 'application_id');
    }

    public function admission(): HasOne
    {
        return $this->hasOne(Admission::class, 'application_id');
    }
}
