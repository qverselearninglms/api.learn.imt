<?php

namespace App\Models\Admission;

use App\Models\Academic\Program;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdmissionCycleRequirement extends ApiModel
{
    protected $table = 'admission_cycle_requirements';
    public $timestamps = false;

    protected $casts = [
        'required_subjects' => 'array',
    ];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AdmissionCycle::class, 'admission_cycle_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }
}
