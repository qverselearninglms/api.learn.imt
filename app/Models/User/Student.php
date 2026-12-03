<?php

namespace App\Models\User;

use App\Models\Academic\Cohort;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\Admission\Admission;
use App\Models\ApiModel;
use App\Models\Clearance\StudentClearance;
use App\Models\Document\StudentDocument;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Hostel\HostelAllocation;
use App\Models\Payment\Invoice;
use App\Models\Result\CgpaHistory;
use App\Models\Result\Grade;
use App\Models\Result\TermResultSummary;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Student extends ApiModel
{
    protected $table = 'students';

    protected $casts = [
        'admission_date' => 'datetime',
        'graduation_date' => 'datetime',
        'date_of_birth' => 'datetime',
        'current_cgpa' => 'decimal:2',
        'imported_at' => 'datetime',
    ];

    // ─── Relationships ──────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function currentLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'current_level_id');
    }

    /** Program Structure Depth, README.md §4.B — set instead of currentLevel for CERTIFICATE students. */
    public function currentCohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class, 'current_cohort_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class);
    }

    public function grades(): HasMany
    {
        return $this->hasMany(Grade::class);
    }

    public function cgpaHistory(): HasMany
    {
        return $this->hasMany(CgpaHistory::class);
    }

    public function termResults(): HasMany
    {
        return $this->hasMany(TermResultSummary::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(StudentDocument::class);
    }

    public function clearances(): HasMany
    {
        return $this->hasMany(StudentClearance::class);
    }

    public function hostelAllocations(): HasMany
    {
        return $this->hasMany(HostelAllocation::class);
    }

    public function sessionStandings(): HasMany
    {
        return $this->hasMany(\App\Models\Progression\StudentSessionStanding::class);
    }

    // ─── Scopes ─────────────────────────────────────────────────

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'ACTIVE');
    }

    public function scopeByStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    public function scopeByProgram(Builder $query, int $programId): Builder
    {
        return $query->where('program_id', $programId);
    }

    public function scopeByLevel(Builder $query, int $levelId): Builder
    {
        return $query->where('current_level_id', $levelId);
    }

    /** Numeric level value (levels.numeric_value), distinct from byLevel()'s FK filter. */
    public function scopeByLevelValue(Builder $query, int $numericValue): Builder
    {
        return $query->whereHas('currentLevel', fn(Builder $q) => $q->where('numeric_value', $numericValue));
    }

    public function scopeByFacultyName(Builder $query, string $facultyName): Builder
    {
        return $query->whereHas('program.department.faculty', fn(Builder $q) => $q->where('name', $facultyName));
    }

    public function scopeByDepartmentName(Builder $query, string $departmentName): Builder
    {
        return $query->whereHas('program.department', fn(Builder $q) => $q->where('name', $departmentName));
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $builder) use ($term) {
            $builder
                ->where('matric_number', 'like', "%{$term}%")
                ->orWhereHas('user', fn (Builder $q) => $q->search($term));
        });
    }
}
