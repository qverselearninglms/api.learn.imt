<?php

namespace App\Modules\ExamClearance\Models;

use App\Models\ApiModel;
use App\Models\Course\CourseOffering;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sync state of one offering's Moodle "Exam cleared" group — the group quiz
 * activities are restricted to (README "Moodle exam lock"). One row per
 * offering; FAILED rows carry the Moodle error, including which web-service
 * function to enable when that's the cause.
 */
class ExamClearanceLmsGroup extends ApiModel
{
    public const GROUP_NAME = 'Exam cleared';

    protected $table = 'exam_clearance_lms_groups';

    protected $casts = [
        'last_synced_at' => 'datetime',
        'member_count' => 'integer',
    ];

    public function courseOffering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'course_offering_id');
    }
}
