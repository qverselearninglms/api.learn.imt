<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use App\Models\Course\CourseOffering;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class MoodleSyncCourse extends ApiModel
{
    protected $table = 'moodle_sync_courses';

    protected $casts = [
        'last_sync_at' => 'datetime',
    ];

    public function courseOffering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'course_offering_id');
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(MoodleSyncAssessment::class, 'moodle_sync_course_id');
    }

    // ─── One Moodle course, every session (2026-11-25) ──────────────────
    // A course keeps one Moodle course; each session's offering of it links
    // to that same Moodle course, so a Moodle course id can have several
    // links (one per session). These pick the right one.

    /** Every link to a Moodle course, oldest session first (so keyBy() keeps the newest). */
    public static function forMoodleCourse(int $moodleCourseId): Collection
    {
        return static::query()->where('moodle_sync_courses.moodle_course_id', $moodleCourseId)
            ->join('course_offerings as o', 'o.id', '=', 'moodle_sync_courses.course_offering_id')
            ->join('academic_sessions as s', 's.id', '=', 'o.academic_session_id')
            ->orderBy('s.start_date')->orderBy('moodle_sync_courses.id')
            ->get(['moodle_sync_courses.*']);
    }

    /** The newest session's link to a Moodle course. */
    public static function currentFor(int $moodleCourseId): ?self
    {
        return static::forMoodleCourse($moodleCourseId)->last()
            ?? static::query()->where('moodle_course_id', $moodleCourseId)->orderByDesc('id')->first();
    }

    /** The offerings (every session) that share a Moodle course. @return list<int> */
    public static function offeringIdsFor(int $moodleCourseId): array
    {
        return static::query()->where('moodle_course_id', $moodleCourseId)->pluck('course_offering_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Link $offering to the Moodle course its course already has in another
     * session, if any. Returns the offering's link (existing or new), or
     * null when the course has no live Moodle course yet.
     */
    public static function reuseFor(CourseOffering $offering): ?self
    {
        $own = static::query()->where('course_offering_id', $offering->id)->first();
        if ($own !== null && $own->moodle_course_id !== null) {
            return $own;
        }

        $sibling = static::query()
            ->whereIn('course_offering_id', CourseOffering::query()->where('course_id', $offering->course_id)->where('id', '!=', $offering->id)->select('id'))
            ->whereNotNull('moodle_course_id')
            ->whereNotIn('sync_status', ['REMOVED_IN_MOODLE', 'FAILED'])
            ->orderByDesc('id')
            ->first();
        if ($sibling === null) {
            return $own;
        }

        $fields = $sibling->only(['moodle_course_id', 'moodle_category_id', 'moodle_short_name', 'moodle_full_name', 'sync_direction', 'created_in_moodle']);
        $link = $own ?? new static(['course_offering_id' => $offering->id]);
        $link->fill($fields + ['sync_status' => 'SYNCED', 'last_sync_at' => now(), 'sync_error' => null]);
        $link->save();

        return $link;
    }
}
