<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * B30 item 12 (2026-09-29 bruno re-audit), completing B25/brief item 9's own
 * "the run should support 'complete' or 'graduate' outcome rather than
 * promote": `POST /promotion-runs` still required `target_session_id`
 * unconditionally, so a SESSION-structured major program's genuinely
 * one-off final session (readiness for it was already relaxed to not
 * require a target — see ReadinessService::sessionClose()) still couldn't
 * actually have a run created for it. Nullable, not dropped/replaced — a
 * SEMESTER-structured major program (every existing one) keeps requiring
 * a real target exactly as before; see PromotionRunController::store()
 * for the conditional requirement and CommitPromotionRunJob for the
 * defensive guard against ever writing a null target for a student who
 * actually needed one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE promotion_runs MODIFY target_session_id INT UNSIGNED NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE promotion_runs MODIFY target_session_id INT UNSIGNED NOT NULL');
    }
};
