<?php

namespace App\Models\Academic;

use App\Models\Admission\AdmissionCycleRequirement;
use App\Models\ApiModel;
use App\Models\Course\ProgramCourse;
use App\Models\Result\GradingScheme;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Program extends ApiModel
{
    protected $table = 'programs';

    /**
     * Canonical program_category values — the one list every validator and
     * the DB enum (latest: 2026_10_07_000001 migration) must match, and the
     * frontend's ProgramCategory type mirrors. NATIONAL_DIPLOMA and
     * HIGHER_NATIONAL_DIPLOMA added 2026-10-07: a Nigerian polytechnic's ND
     * and HND are distinct categories. DIPLOMA is kept for legacy rows.
     */
    public const CATEGORIES = [
        'DEGREE',
        'POSTGRADUATE',
        'NATIONAL_DIPLOMA',
        'HIGHER_NATIONAL_DIPLOMA',
        'CERTIFICATE',
        'DIPLOMA',
        'SECONDARY_SCHOOL',
        'FOUNDATIONAL',
        'PART_TIME',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** Major-Program Scoping, README.md §4.A — administrative scope, orthogonal to program_category. */
    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function programCourses(): HasMany
    {
        return $this->hasMany(ProgramCourse::class);
    }

    public function cycleRequirements(): HasMany
    {
        return $this->hasMany(AdmissionCycleRequirement::class);
    }

    /**
     * The AcademicUnit node ABOVE this program in the tree — set when
     * department_id is null (a program with no real Department to anchor
     * under, e.g. a secondary-school Stream) so Moodle category push
     * still has a parent to attach to.
     */
    public function parentAcademicUnit(): BelongsTo
    {
        return $this->belongsTo(AcademicUnit::class, 'parent_academic_unit_id');
    }

    /**
     * The mirror AcademicUnit node FOR this program (if one exists) —
     * distinct from parentAcademicUnit, which is the node above it.
     */
    public function academicUnit(): HasOne
    {
        return $this->hasOne(AcademicUnit::class);
    }

    public function gradingScheme(): BelongsTo
    {
        return $this->belongsTo(GradingScheme::class);
    }

    /** README.md §4.D — lowest Level a fresh admission offer can target; null = no restriction. */
    /** Where direct-entry students start (2026-11-28); null = no direct entry. */
    public function directEntryLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'direct_entry_level_id');
    }

    public function entryLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'entry_level_id');
    }

    /** Certificate's replacement for Session/Semester/Level — README.md §4.B. */
    public function cohorts(): HasMany
    {
        return $this->hasMany(Cohort::class);
    }

    public function isCreditWeighted(): bool
    {
        return $this->gradingScheme?->isCreditWeighted() ?? true;
    }
}
