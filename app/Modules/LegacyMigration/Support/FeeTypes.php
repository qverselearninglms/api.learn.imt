<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Support\Facades\DB;

/**
 * Picks the fee type an imported payment is credited to - the SAME one the
 * app itself will later look up, so an already-paid fee is recognised and
 * never charged again:
 *
 *  - Application / Acceptance: what AdmissionStageProgressService::
 *    resolveFeeType() picks (active, category, the major program's own
 *    first, then institution-wide), unless pinned in config.
 *  - Tuition, current session: the active tuition fee type for that session
 *    (or institution-wide), the one the bursary bills returning students with.
 *  - Tuition, past sessions: an INACTIVE archive fee type per session
 *    ("Tuition Fee (legacy 2024/2025)"), only holding history. It is never
 *    billed (inactive, not mandatory), so no one is charged for it.
 *  - Nothing set up yet (2026-11-13: "let the migration run before anything
 *    is set in the portal"): an INACTIVE placeholder per category (and per
 *    session for tuition) holds the paid invoice. Once Fee Management has
 *    the real fee type, re-running the payments step moves those invoices
 *    onto it (PaymentsStep::relinkPlaceholder), so the fee is still
 *    recognised as paid.
 */
class FeeTypes
{
    /** Marks a placeholder fee type (description), so it can be found and replaced later. */
    public const PLACEHOLDER = 'Legacy migration placeholder: paid on the old portal before this fee was set up here. History only; never billed.';

    private array $cache = [];

    public function __construct(private readonly RunContext $ctx, private readonly Lookups $lookups)
    {
    }

    /** The fee type to credit; a placeholder when the portal has none yet (never null unless $placeholder is false). */
    public function resolve(string $category, ?int $sessionId, bool $isCurrentSession, bool $placeholder = true): ?object
    {
        $real = $this->real($category, $sessionId, $isCurrentSession);

        return $real ?? ($placeholder ? $this->placeholder($category, $category === 'TUITION' ? $sessionId : null) : null);
    }

    private function real(string $category, ?int $sessionId, bool $isCurrentSession): ?object
    {
        $key = "$category:" . ($sessionId ?? 'x') . ':' . (int) $isCurrentSession;
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $pinned = config("legacy_migration.fee_types.$category");
        if ($pinned) {
            return $this->cache[$key] = DB::table('fee_types')->where('id', $pinned)->first();
        }

        if ($category === 'TUITION' && ! $isCurrentSession) {
            return $this->cache[$key] = $this->archiveTuition($sessionId);
        }

        $majorProgramId = $this->lookups->majorProgramId();
        $base = DB::table('fee_types')->where('category', $category)->where('is_active', true);
        $candidates = (clone $base)
            ->where(fn ($q) => $q->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id'))
            ->get();

        $best = $candidates->sortBy(fn ($f) => [
            $f->major_program_id === null ? 1 : 0,
            $category === 'TUITION' ? ($f->session_id == $sessionId ? 0 : ($f->session_id === null ? 1 : 2)) : 0,
            $f->id,
        ])->first();

        if ($best !== null && $category === 'TUITION' && $best->session_id !== null && $best->session_id != $sessionId) {
            $best = null;   // a tuition fee for another session is not this session's tuition
        }

        return $this->cache[$key] = $best;
    }

    private function placeholder(string $category, ?int $sessionId): object
    {
        $key = "placeholder:$category:" . ($sessionId ?? 'x');
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $session = $sessionId !== null && $sessionId > 0 ? DB::table('academic_sessions')->where('id', $sessionId)->value('name') : null;
        $name = ucfirst(strtolower($category)) . ' Fee (legacy' . ($session ? " $session" : '') . ', set up later)';
        $existing = DB::table('fee_types')->where('name', $name)->where('category', $category)->where('description', self::PLACEHOLDER)->first();
        if ($existing !== null) {
            return $this->cache[$key] = $existing;
        }

        $row = [
            'name' => $name,
            'description' => self::PLACEHOLDER,
            'amount' => 0,
            'category' => $category,
            'session_id' => $sessionId,
            'major_program_id' => $this->lookups->majorProgramId(),
            'student_type' => 'ALL',
            'is_recurring' => false,
            'is_active' => false,
            'is_mandatory' => false,
            'allow_installments' => true,
        ];
        $id = $this->ctx->insert('fee_types', $row);
        $this->ctx->count('fee_type', 'created');
        $this->ctx->info('FEE_TYPE_PLACEHOLDER', 'invoice', null, null, "No active $category fee type" . ($session ? " for $session" : '') . " yet, so paid fees are kept on \"$name\". After creating the real fee type in Fee Management, run the payments step again: it moves these invoices onto it.");

        return $this->cache[$key] = (object) ($row + ['id' => $id]);
    }

    private function archiveTuition(?int $sessionId): object
    {
        $name = 'Tuition Fee (legacy ' . ($sessionId !== null && $sessionId > 0 ? DB::table('academic_sessions')->where('id', $sessionId)->value('name') : 'unknown session') . ')';
        $existing = DB::table('fee_types')->where('name', $name)->where('category', 'TUITION')->first();
        if ($existing !== null) {
            return $existing;
        }

        $row = [
            'name' => $name,
            'description' => 'Tuition paid on the old ODL portal (Credo). History only; never billed.',
            'amount' => 0,
            'category' => 'TUITION',
            'session_id' => $sessionId,
            'major_program_id' => $this->lookups->majorProgramId(),
            'student_type' => 'ALL',
            'is_recurring' => false,
            'is_active' => false,
            'is_mandatory' => false,
            'allow_installments' => true,
        ];
        $id = $this->ctx->insert('fee_types', $row);
        $this->ctx->count('fee_type', 'created');

        return (object) ($row + ['id' => $id]);
    }
}
