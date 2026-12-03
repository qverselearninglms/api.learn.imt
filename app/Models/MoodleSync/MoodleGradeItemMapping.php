<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleGradeItemMapping extends ApiModel
{
    protected $table = 'moodle_grade_item_mappings';

    protected $casts = ['grade_max' => 'decimal:2'];

    public function syncCourse(): BelongsTo
    {
        return $this->belongsTo(MoodleSyncCourse::class, 'moodle_sync_course_id');
    }
}
