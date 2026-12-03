<?php

namespace App\Models\Academic;

use App\Models\Admission\AdmissionCycle;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicSession extends ApiModel
{
    protected $table = 'academic_sessions';

    protected $casts = [
        'is_active' => 'boolean',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'locked_at' => 'datetime',
    ];

    /**
     * The active session that applies to a major program (2026-10-28): its
     * own, else the institution-wide one. Each major program can run its own
     * active session (production: "2026/2027" twice, for major programs 1
     * and 2), so "the first active session" picked an arbitrary one. With no
     * major program known, only an institution-wide session — or the single
     * active session when there is exactly one — is unambiguous.
     */
    public static function activeFor(?int $majorProgramId): ?self
    {
        $active = static::query()->where('is_active', true);

        if ($majorProgramId !== null) {
            $own = (clone $active)->where('major_program_id', $majorProgramId)->first();
            if ($own !== null) {
                return $own;
            }
        }

        $shared = (clone $active)->whereNull('major_program_id')->first();
        if ($shared !== null || $majorProgramId !== null) {
            return $shared;
        }

        $all = (clone $active)->limit(2)->get();

        return $all->count() === 1 ? $all->first() : null;
    }

    public function semesters(): HasMany
    {
        return $this->hasMany(Semester::class);
    }

    /** Major-Program Scoping, README.md §4.B — null = institution-wide shared session (today's exact behavior). */
    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function admissionCycles(): HasMany
    {
        return $this->hasMany(AdmissionCycle::class, 'session_id');
    }

    public function lockedByUser(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'locked_by');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }
}
