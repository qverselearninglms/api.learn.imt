<?php

namespace App\Models\Result;

use App\Models\ApiModel;

class GradePullJob extends ApiModel
{
    protected $table = 'grade_pull_jobs';

    protected $casts = [
        'error_summary' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
