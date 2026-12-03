<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Local bookkeeping of what we last told Moodle a cohort's membership is —
 * not a source of truth for course access (Moodle's own cohort-sync
 * enrolment method is that), only used to compute an add/remove diff on
 * manual reconciliation. See the migration's docblock for why this exists.
 */
class MoodleSyncCohortMember extends ApiModel
{
    protected $table = 'moodle_sync_cohort_members';

    public $timestamps = false;

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(MoodleSyncCohort::class, 'moodle_sync_cohort_id');
    }

    public function syncUser(): BelongsTo
    {
        return $this->belongsTo(MoodleSyncUser::class, 'moodle_sync_user_id');
    }
}
