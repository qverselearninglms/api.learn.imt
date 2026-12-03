<?php

namespace App\Models\Admission;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicationAcademicRecord extends ApiModel
{
    protected $table = 'application_academic_records';

    public function application(): BelongsTo
    {
        return $this->belongsTo(AdmissionApplication::class, 'application_id');
    }
}
