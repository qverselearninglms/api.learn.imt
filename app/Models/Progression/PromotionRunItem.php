<?php

namespace App\Models\Progression;

use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\ApiModel;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromotionRunItem extends ApiModel
{
    protected $table = 'promotion_run_items';

    protected $casts = [
        'exception_codes' => 'array',
        'overridden_at' => 'datetime',
        'committed_at' => 'datetime',
        'gpa' => 'decimal:2',
        'cgpa' => 'decimal:2',
        'outstanding_amount' => 'decimal:2',
        // Two-phase progression (2026-11-24): what the commit changed for this student, for the UI and for reverse.
        'level_adjusted' => 'boolean',
        'dropped_enrollment_ids' => 'array',
        'cancelled_invoice_ids' => 'array',
        'created_invoice_ids' => 'array',
        'fee_adjustment_needed' => 'boolean',
    ];

    /** The level phase 1 provisionally put the student at in the target session (null when no provisional standing existed). */
    public function provisionalLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'provisional_level_id');
    }

    public function promotionRun(): BelongsTo
    {
        return $this->belongsTo(PromotionRun::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function sourceStanding(): BelongsTo
    {
        return $this->belongsTo(StudentSessionStanding::class, 'source_standing_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function currentLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'current_level_id');
    }

    public function proposedNextLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'proposed_next_level_id');
    }

    public function finalNextLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'final_next_level_id');
    }

    public function overriddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'overridden_by');
    }

    public function isOverridden(): bool
    {
        return $this->overridden_by !== null;
    }
}
