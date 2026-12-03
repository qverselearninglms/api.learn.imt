<?php

namespace App\Models\Progression;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PromotionRun extends ApiModel
{
    protected $table = 'promotion_runs';

    protected $casts = [
        'counts' => 'array',
        'committed_at' => 'datetime',
        'reversed_at' => 'datetime',
        'locked_semester_ids' => 'array',
        'locked_session' => 'boolean',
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

    public function committedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'committed_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PromotionRunItem::class);
    }

    /**
     * The standings this run PRODUCED (target session, state OPEN at commit time — VOIDED after a
     * reverse) — not the SOURCE standings it finalized, which share the same promotion_run_id FK.
     * Filtered by session id, not state, so it still resolves correctly after a reverse voids them.
     */
    public function targetStandings(): HasMany
    {
        return $this->hasMany(StudentSessionStanding::class, 'promotion_run_id')->where('academic_session_id', $this->target_session_id);
    }

    /**
     * Two-phase progression (2026-11-24) — reversible only while nothing has
     * happened downstream SINCE THE COMMIT: no target-session enrollment was
     * created and no target-session payment was made after committed_at, and
     * no invoice this run created has been paid. Registrations and payments
     * made during phase 1 (the provisional period, before the commit) no
     * longer block a reverse — the reverse puts those students back on their
     * provisional standing, it never removes what they did there.
     */
    public function isReversible(): bool
    {
        if ($this->status !== 'COMMITTED') {
            return false;
        }

        $studentIds = $this->items()->pluck('student_id');
        if ($studentIds->isEmpty() || $this->target_session_id === null) {
            return true;
        }

        $since = $this->committed_at;
        $targetSemesterIds = \App\Models\Academic\Semester::query()->where('academic_session_id', $this->target_session_id)->pluck('id');

        $hasNewEnrollment = \App\Models\Enrollment\StudentEnrollment::query()
            ->whereIn('student_id', $studentIds)
            ->whereIn('semester_id', $targetSemesterIds)
            ->when($since !== null, fn ($q) => $q->where('created_at', '>', $since))
            ->exists();
        if ($hasNewEnrollment) {
            return false;
        }

        $hasNewPayment = \App\Models\Payment\Payment::query()
            ->where('status', 'COMPLETED')
            ->when($since !== null, fn ($q) => $q->where(fn ($qq) => $qq->where('paid_at', '>', $since)->orWhere('verified_at', '>', $since)))
            ->whereHas('invoice', fn ($q) => $q->where('session_id', $this->target_session_id)->whereIn('student_id', $studentIds))
            ->exists();
        if ($hasNewPayment) {
            return false;
        }

        $createdInvoiceIds = $this->items()->whereNotNull('created_invoice_ids')->pluck('created_invoice_ids')->flatten()->filter()->all();

        return $createdInvoiceIds === []
            || ! \App\Models\Payment\Invoice::query()->whereIn('id', $createdInvoiceIds)->where('amount_paid', '>', 0)->exists();
    }
}
