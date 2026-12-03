<?php

namespace App\Models\Progression;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Two-phase progression (2026-11-24) — phase 1 "open the next session": who
 * moved a major program from a source session into its next session, when,
 * and how many students got a provisional target standing. One row per
 * (source, target); a re-run tops the counts up instead of adding a row.
 */
class SessionTransition extends ApiModel
{
    protected $table = 'session_transitions';

    protected $casts = [
        'provisional_count' => 'integer',
        'skipped_count' => 'integer',
    ];

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function sourceSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'source_session_id');
    }

    public function targetSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'target_session_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** API shape (docs/two-phase-progression/API_CONTRACTS.md §1). */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'major_program_id' => $this->major_program_id,
            'source_session_id' => $this->source_session_id,
            'source_session' => $this->sourceSession !== null ? ['id' => $this->sourceSession->id, 'name' => $this->sourceSession->name] : null,
            'target_session_id' => $this->target_session_id,
            'target_session' => $this->targetSession !== null ? ['id' => $this->targetSession->id, 'name' => $this->targetSession->name] : null,
            'provisional_count' => (int) $this->provisional_count,
            'skipped_count' => (int) $this->skipped_count,
            'created_by' => $this->createdBy !== null ? ['id' => $this->createdBy->id, 'name' => trim(($this->createdBy->first_name ?? '') . ' ' . ($this->createdBy->last_name ?? ''))] : null,
            'created_at' => optional($this->created_at)?->toISOString(),
        ];
    }
}
