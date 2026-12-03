<?php

namespace App\Models\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdmissionProgramChoice extends ApiModel
{
    protected $table = 'admission_program_choices';

    /**
     * The applicant's current choice: prefer a choice attached to an active
     * session or an open admission cycle, including an inactive admissions
     * session selected from the admissions cycle list.
     */
    protected $casts = ['entry_verified_at' => 'datetime'];

    /**
     * Direct entry (2026-11-28): an admin's check of the qualification is for
     * this programme and entry mode; changing either clears it.
     */
    protected static function booted(): void
    {
        static::saving(function (self $choice) {
            if ($choice->exists && ($choice->isDirty('entry_mode') || $choice->isDirty('program_id'))) {
                $choice->entry_verification_status = null;
                $choice->entry_level_id = null;
                $choice->entry_verified_by = null;
                $choice->entry_verified_at = null;
            }
        });
    }

    public static function currentFor(int $userId): ?self
    {
        return static::query()->with(['program', 'majorProgram'])
            ->where('user_id', $userId)
            ->whereHas('session', fn ($query) => $query
                ->where('is_active', true)
                ->orWhereHas('admissionCycles', fn ($cycles) => $cycles->where('status', 'OPEN')))
            ->latest('id')
            ->first();
    }

    /** The chosen major program, or the chosen program's own when none was picked directly. */
    public function resolvedMajorProgramId(): ?int
    {
        $id = $this->major_program_id ?? $this->program?->major_program_id;

        return $id !== null ? (int) $id : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'session_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }
}
