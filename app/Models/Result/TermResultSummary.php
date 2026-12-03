<?php

namespace App\Models\Result;

use App\Models\ApiModel;
use App\Models\Academic\Semester;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TermResultSummary extends ApiModel
{
    protected $table = 'term_result_summaries';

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
