<?php

namespace App\Models\Progression;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\ApiModel;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentSessionStanding extends ApiModel
{
    protected $table = 'student_session_standings';

    protected $casts = [
        'decided_at' => 'datetime',
        'debt_override_at' => 'datetime',
        'gpa' => 'decimal:2',
        'cgpa' => 'decimal:2',
        'outstanding_amount' => 'decimal:2',
        'is_provisional' => 'boolean',
    ];

    /** Two-phase progression (2026-11-24): the source-session standing a provisional standing was moved on from. */
    public function provisionalSourceStanding(): BelongsTo
    {
        return $this->belongsTo(self::class, 'provisional_source_standing_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function nextLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'next_level_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function debtOverrideByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'debt_override_by');
    }

    public function promotionRun(): BelongsTo
    {
        return $this->belongsTo(PromotionRun::class, 'promotion_run_id');
    }

    public function hasDebtOverride(): bool
    {
        return $this->debt_override_by !== null;
    }

    /** Effective financial_status: OWING_ALLOWED while a debt override is active, whatever's stored. */
    public function effectiveFinancialStatus(): ?string
    {
        if ($this->hasDebtOverride() && $this->financial_status === 'OWING') {
            return 'OWING_ALLOWED';
        }

        return $this->financial_status;
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('state', 'OPEN');
    }
}
