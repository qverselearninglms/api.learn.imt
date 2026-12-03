<?php

namespace App\Modules\Admission\Services;

use App\Models\Admission\AdmissionSequenceRuleSetting;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Collection;

/**
 * A24, "Dynamic, Major-Program-Scoped Sequence Rules" (approved by
 * product 2026-09-15). The 6 fixed Precedence rule codes below map
 * 1:1 onto the existing INVALID_STAGE_SEQUENCE reasons
 * AdmissionStepService::validateStageSequenceForScope() already throws
 * (the "positive" phrasing here, e.g. COMPLETE_MUST_BE_LAST, is
 * deliberately different from the error code itself, e.g.
 * COMPLETE_NOT_LAST — SCHEMA_CHANGES.md §1's own note: the error stays
 * exactly what it already is; only this settings table's codes read as
 * "is this rule ON"). The 3 Integrity checks (duplicate-type,
 * missing-type, missing-complete) are never represented here — they
 * stay permanently enforced everywhere, per product's explicit
 * confirmation.
 */
class AdmissionSequenceRuleService
{
    public const RULE_CODES = [
        'COMPLETE_MUST_BE_LAST',
        'FORM_AFTER_PROGRAM_CHOICE',
        'PROGRAM_CHOICE_AFTER_MAJOR_PROGRAM_CHOICE',
        'MAJOR_PROGRAM_CHOICE_MUST_BE_FIRST',
        'ACCEPTANCE_PAYMENT_AFTER_DECISION',
        'TUITION_PAYMENT_AFTER_DECISION',
    ];

    public function __construct(private readonly AuditService $audit)
    {
    }

    /**
     * API_CONTRACTS.md §1 — every known rule code for the requested
     * scope, each with its resolved state, so the frontend never has to
     * hand-maintain the list of codes itself.
     *
     * @return list<array{id: ?int, ruleCode: string, enabled: bool, source: string}>
     */
    public function resolve(?int $majorProgramId): array
    {
        $ownRows = AdmissionSequenceRuleSetting::query()
            ->where('major_program_id', $majorProgramId)
            ->get()
            ->keyBy('rule_code');

        $defaultRows = $majorProgramId === null
            ? new Collection()
            : AdmissionSequenceRuleSetting::query()->whereNull('major_program_id')->get()->keyBy('rule_code');

        return collect(self::RULE_CODES)->map(function (string $ruleCode) use ($ownRows, $defaultRows) {
            if ($ownRows->has($ruleCode)) {
                $row = $ownRows->get($ruleCode);

                return ['id' => $row->id, 'ruleCode' => $ruleCode, 'enabled' => $row->enabled, 'source' => 'own'];
            }

            if ($defaultRows->has($ruleCode)) {
                $row = $defaultRows->get($ruleCode);

                return ['id' => null, 'ruleCode' => $ruleCode, 'enabled' => $row->enabled, 'source' => 'default'];
            }

            return ['id' => null, 'ruleCode' => $ruleCode, 'enabled' => true, 'source' => 'builtin'];
        })->values()->all();
    }

    /**
     * SCHEMA_CHANGES.md §1's resolution helper — own row -> institution-
     * default row -> hardcoded true (today's exact behavior when no row
     * exists anywhere). Called from
     * AdmissionStepService::validateStageSequenceForScope() to decide
     * whether to even run a given Precedence check.
     */
    public function isRuleEnabled(string $ruleCode, ?int $majorProgramId): bool
    {
        $own = AdmissionSequenceRuleSetting::query()
            ->where('major_program_id', $majorProgramId)
            ->where('rule_code', $ruleCode)
            ->first();

        if ($own !== null) {
            return $own->enabled;
        }

        if ($majorProgramId !== null) {
            $default = AdmissionSequenceRuleSetting::query()
                ->whereNull('major_program_id')
                ->where('rule_code', $ruleCode)
                ->first();

            if ($default !== null) {
                return $default->enabled;
            }
        }

        return true;
    }

    /** API_CONTRACTS.md §2 — upsert semantics: creates the row if it doesn't exist, updates it if it does. */
    public function setRule(?int $majorProgramId, string $ruleCode, bool $enabled, User $admin): AdmissionSequenceRuleSetting
    {
        $setting = AdmissionSequenceRuleSetting::query()->updateOrCreate(
            ['major_program_id' => $majorProgramId, 'rule_code' => $ruleCode],
            ['enabled' => $enabled, 'updated_by_user_id' => $admin->id]
        );

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'UPDATE',
            'entityType' => 'AdmissionSequenceRuleSetting',
            'entityId' => $setting->id,
            'newValues' => ['majorProgramId' => $majorProgramId, 'ruleCode' => $ruleCode, 'enabled' => $enabled],
        ]);

        return $setting;
    }

    /** Removes a scope's own override so it falls back to the next level in the resolution order. */
    public function clearOverride(AdmissionSequenceRuleSetting $setting, User $admin): void
    {
        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'DELETE',
            'entityType' => 'AdmissionSequenceRuleSetting',
            'entityId' => $setting->id,
            'oldValues' => ['majorProgramId' => $setting->major_program_id, 'ruleCode' => $setting->rule_code, 'enabled' => $setting->enabled],
        ]);

        $setting->delete();
    }
}
