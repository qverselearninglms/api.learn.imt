<?php

namespace App\Models\Result;

use App\Models\ApiModel;
use App\Models\Course\CourseOffering;
use App\Modules\Result\Enums\SheetStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResultSheet extends ApiModel
{
    protected $table = 'result_sheets';

    protected $casts = [
        'last_pulled_at' => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    public function offering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'course_offering_id');
    }

    public static function forOffering(int $offeringId): self
    {
        return self::query()->firstOrCreate(['course_offering_id' => $offeringId], ['status' => 'DRAFT']);
    }

    /** Sheet status = the lowest status among its grades (used after any per-grade transition). No grades: unchanged. */
    public function syncStatusFromGrades(): self
    {
        $statuses = Grade::query()
            ->join('course_offerings', function ($j) {
                $j->on('course_offerings.course_id', '=', 'grades.course_id')->on('course_offerings.semester_id', '=', 'grades.semester_id');
            })
            ->where('course_offerings.id', $this->course_offering_id)
            ->pluck('grades.status');

        if ($statuses->isEmpty()) {
            return $this;
        }

        $lowest = $statuses->map(fn ($s) => SheetStatus::from($s))->sortBy(fn (SheetStatus $s) => $s->rank())->first();
        $this->update(['status' => $lowest->value]);

        return $this;
    }
}
