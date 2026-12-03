<?php

namespace App\Models\User;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A supporting document on a deferment request (2026-12-03). */
class StudentDefermentDocument extends ApiModel
{
    protected $table = 'student_deferment_documents';

    public function deferment(): BelongsTo
    {
        return $this->belongsTo(StudentDeferment::class, 'deferment_id');
    }
}
