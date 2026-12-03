<?php

namespace App\Models\Result;

use App\Models\Academic\Semester;
use App\Models\ApiModel;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CgpaHistory extends ApiModel
{
    protected $table = 'cgpa_history';
    public $timestamps = false;

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }
}
