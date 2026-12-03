<?php

namespace App\Modules\Academic\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;

/**
 * Backend brief item 9 / B25 (2026-09-28) — Certificate and Foundational
 * programmes run per session, not per semester, sometimes a single
 * one-off session. Rather than teaching every semester-keyed table in the
 * results/promotion pipeline to tolerate a null semester_id, a
 * SESSION-structured major program's session gets exactly one auto-managed
 * "whole session" Semester, resolved (or created once) here — every
 * existing semester-keyed code path then works completely unchanged.
 * `is_auto_semester` marks it so it's never offered to an admin as a real
 * pick, and so this resolver can find it idempotently.
 */
class SessionSemesterResolver
{
    public function forSession(AcademicSession $session): Semester
    {
        // firstOrCreate, not find-then-create — two concurrent offering
        // creations for the same brand-new session must never each create
        // their own "Full Session" row.
        return Semester::query()->firstOrCreate(
            ['academic_session_id' => $session->id, 'is_auto_semester' => true],
            [
                'name' => 'Full Session',
                'start_date' => $session->start_date,
                'end_date' => $session->end_date,
                'is_active' => (bool) $session->is_active,
                'registration_start' => $session->start_date,
                'registration_end' => $session->end_date,
            ]
        );
    }
}
