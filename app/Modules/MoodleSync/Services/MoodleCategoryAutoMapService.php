<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Configuration\FeatureFlag;
use App\Models\Configuration\FeatureRegistry;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\MoodleSync\MoodleSyncReconcilePreview;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Support\StructureProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Moodle category auto-map (2026-10-09) — maps a major program's pulled-but-
 * unmapped Moodle categories onto the portal's academic structure in bulk,
 * instead of resolving each category by hand.
 *
 * How it works:
 *  1. PREVIEW reads the live Moodle tree under the major program's root
 *     category and classifies every category by its depth below that root,
 *     using the major program's structure profile (StructureProfile): depth 1
 *     is a FACULTY ("School"), depth 3 a PROGRAM ("ND"/"HND"), and so on. A
 *     profile namePattern raises or lowers confidence. Each category gets a
 *     suggested type, an entity name and code, a 0–100 confidence and a
 *     plain-language reason. A child's confidence never exceeds its parent's,
 *     because it can't be created until its parent is.
 *  2. APPLY processes the preview top-down. Only categories at or above
 *     CONFIDENCE_THRESHOLD (80) are applied, unless the admin overrides them;
 *     anything else is skipped and reported. Each category either links to
 *     an existing entity with the same name or creates one, then its
 *     placeholder unit becomes the real mirror node and `unit:{id}` is
 *     written back to Moodle's idnumber so later pulls match it directly.
 *
 * Hidden Moodle categories are included exactly like visible ones.
 * Preview/apply reuse moodle_sync_reconcile_previews (module
 * "category-mapping"): same 15-minute expiry, same "Moodle changed since the
 * preview" 409, same per-module lock as pull and reconcile.
 */
class MoodleCategoryAutoMapService
{
    public const MODULE = 'category-mapping';
    public const CONFIDENCE_THRESHOLD = 80;
    public const FEATURE_KEY = 'moodle_category_automap';
    private const PREVIEW_TTL_MINUTES = 15;

    public function __construct(
        private readonly MoodleApiClient $api,
        private readonly CategoryEntityFactory $factory,
        private readonly AuditService $audit,
    ) {
    }

    // ------------------------------------------------------------------
    // Preview
    // ------------------------------------------------------------------

    public function preview(int $majorProgramId, User $admin): array
    {
        $this->assertFeatureEnabled();
        $majorProgram = MajorProgram::query()->findOrFail($majorProgramId);
        $profile = $this->profileFor($majorProgram);
        $rootId = $this->rootCategoryId($majorProgram);

        [$live, $hash] = $this->snapshot($rootId, $profile);
        $nodes = $this->classify($live, $rootId, $profile, $majorProgram->id);

        // Suggestions are kept on each mapping row so GET /needs-mapping can show them too.
        foreach ($nodes as $node) {
            if ($node['action'] === 'MAP') {
                MoodleSyncCategory::query()->whereKey($node['mappingId'])->update([
                    'suggested_type_code' => $node['typeCode'],
                    'suggested_code' => $node['entity']['code'] ?? null,
                    'suggestion_confidence' => $node['confidence'],
                    'suggestion_reason' => mb_substr($node['reason'], 0, 255),
                ]);
            }
        }

        $preview = MoodleSyncReconcilePreview::query()->create([
            'module' => self::MODULE,
            'changes' => ['majorProgramId' => $majorProgram->id, 'rootMoodleCategoryId' => $rootId, 'nodes' => $nodes],
            'moodle_hash' => $hash,
            'created_by' => $admin->id,
            'expires_at' => now()->addMinutes(self::PREVIEW_TTL_MINUTES),
        ]);

        $summary = $this->summarize($nodes);
        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncReconcilePreview', 'entityId' => 0, 'newValues' => ['module' => self::MODULE, 'direction' => 'AUTO_MAP_PREVIEW', 'majorProgramId' => $majorProgram->id, 'summary' => $summary]]);

        return [
            'previewId' => $preview->id,
            'majorProgramId' => $majorProgram->id,
            'rootMoodleCategoryId' => $rootId,
            'confidenceThreshold' => self::CONFIDENCE_THRESHOLD,
            'expiresAt' => $preview->expires_at->toISOString(),
            'summary' => $summary,
            'nodes' => $nodes,
        ];
    }

    /**
     * Classifies every category under the root, parents before children.
     *
     * @param array<int, array<string, mixed>> $live Moodle categories under the root, keyed by id, sorted by depth.
     * @return list<array<string, mixed>>
     */
    private function classify(array $live, int $rootId, StructureProfile $profile, int $majorProgramId): array
    {
        $this->factory->resetReservations();
        $mappings = MoodleSyncCategory::query()->with('academicUnit.type', 'academicUnit.department', 'academicUnit.faculty')
            ->whereIn('moodle_category_id', array_keys($live))->get()->keyBy('moodle_category_id');

        $nodes = [];
        foreach ($live as $id => $category) {
            $parentId = (int) ($category['parent'] ?? 0);
            $parent = $nodes[$parentId] ?? null;
            $mapping = $mappings->get($id);

            $node = [
                'moodleId' => $id,
                'mappingId' => $mapping?->id,
                'name' => (string) $category['name'],
                'parentMoodleId' => $parentId === $rootId ? null : $parentId,
                'depth' => $category['_depth'],
                'hidden' => ! (bool) ($category['visible'] ?? true) || ($parent['hidden'] ?? false),
                'currentTypeCode' => $mapping?->academicUnit?->type?->code,
                'typeCode' => null,
                'action' => 'MAP',
                'confidence' => 0,
                'reason' => '',
                'willApply' => false,
            ];

            if ($mapping === null) {
                $node = array_merge($node, ['action' => 'NOT_PULLED', 'reason' => 'Not pulled into the portal yet — run "Pull All from Moodle" first.']);
            } elseif (! $mapping->needs_mapping && $node['currentTypeCode'] !== 'UNMAPPED') {
                $node = array_merge($node, ['action' => 'ALREADY_MAPPED', 'typeCode' => $node['currentTypeCode'], 'confidence' => 100, 'reason' => 'Already mapped.']);
                $node['entity'] = $this->existingEntity($mapping);
            } elseif (($level = $profile->levelForDepth($node['depth'])) === null) {
                $node = array_merge($node, ['action' => 'BEYOND_PROFILE', 'reason' => "Depth {$node['depth']} is deeper than the structure profile."]);
            } else {
                $node = $this->classifyAgainstLevel($node, $level, $profile, $parent, $nodes, $majorProgramId);

                if ($parent !== null && $parent['action'] !== 'ALREADY_MAPPED') {
                    if ($parent['action'] !== 'MAP') {
                        $node['confidence'] = 0;
                        $node['reason'] .= " Parent '{$parent['name']}' can't be mapped.";
                    } elseif ($parent['confidence'] < $node['confidence']) {
                        $node['confidence'] = $parent['confidence'];
                        $node['reason'] .= " Limited by parent '{$parent['name']}' ({$parent['confidence']}).";
                    }
                }
            }

            if ($node['hidden']) {
                $node['reason'] .= ' Hidden in Moodle — included.';
            }
            $node['reason'] = trim($node['reason']);
            $node['willApply'] = $node['action'] === 'MAP' && $node['confidence'] >= self::CONFIDENCE_THRESHOLD;
            $nodes[$id] = $node;
        }

        return array_values($nodes);
    }

    /**
     * Scores one category against the profile entry for its depth.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $level
     * @param array<string, mixed>|null $parent
     * @param array<int, array<string, mixed>> $nodes Already-classified ancestors.
     */
    private function classifyAgainstLevel(array $node, array $level, StructureProfile $profile, ?array $parent, array $nodes, int $majorProgramId): array
    {
        $captures = $profile->match($level, $node['name']);

        // The name doesn't fit this depth but matches a deeper entry's pattern
        // (e.g. "ND I" right under "ND GNS COURSES", where there's no programme):
        // classify it as that deeper type, at most 85% sure.
        $shiftedFrom = null;
        if ($captures === null && ($deeper = $profile->deeperMatch($node['depth'], $node['name'])) !== null) {
            $shiftedFrom = $level['label'] ?? ucfirst(strtolower($level['typeCode']));
            [$level, $captures] = $deeper;
        }

        $type = $level['typeCode'];
        $label = $level['label'] ?? ucfirst(strtolower($type));
        $node['typeCode'] = $type;

        switch ($type) {
            case 'FACULTY':
            case 'DEPARTMENT':
                $name = CategoryEntityFactory::cleanName($node['name']);
                [$node['confidence'], $node['reason']] = match (true) {
                    $captures === null => [30, "Depth {$node['depth']} should be a {$label}, but the name doesn't match the profile pattern."],
                    isset($level['namePattern']) => [95, "Depth {$node['depth']} is a {$label} and the name matches the profile pattern."],
                    default => [80, "Depth {$node['depth']} is a {$label} in the structure profile."],
                };
                // A department is only looked up inside an already-existing faculty;
                // under a faculty this same apply will create, it must be new too.
                $faculty = $type === 'DEPARTMENT' ? $this->nearest($parent, $nodes, 'FACULTY') : null;
                $existing = match (true) {
                    $type === 'FACULTY' => $this->factory->findFaculty($name, $majorProgramId),
                    $faculty === null => $this->factory->findDepartment($name, null),
                    ($faculty['entity']['existingId'] ?? null) !== null => $this->factory->findDepartment($name, $faculty['entity']['existingId']),
                    default => null,
                };
                $node['entity'] = [
                    'name' => $existing?->name ?? $name,
                    'code' => $existing?->code ?? $this->factory->uniqueCode(CategoryEntityFactory::codeBase($name), $type === 'FACULTY' ? 'faculties' : 'departments', 10),
                    'existingId' => $existing?->id,
                ];
                if ($existing !== null) {
                    $node['reason'] .= " Will link to the existing {$label} '{$existing->name}' ({$existing->code}).";
                }
                break;

            case 'PROGRAM':
                $spec = $captures === null ? null : $profile->programSpec($level, $captures);
                if ($captures === null) {
                    [$node['confidence'], $node['reason']] = [30, "Depth {$node['depth']} should be a {$label}, but the name doesn't match the profile pattern."];
                    break;
                }
                if ($spec === null) {
                    [$node['confidence'], $node['reason']] = [40, "No program defaults in the profile for '" . ($captures[1] ?? $node['name']) . "'."];
                    break;
                }
                [$key, $defaults] = $spec;
                $department = $this->nearest($parent, $nodes, 'DEPARTMENT');
                $subject = CategoryEntityFactory::departmentSubject($department['entity']['name'] ?? $node['name']);
                $name = trim("{$defaults['degreeType']} {$subject}");
                $existing = $department === null || ($department['entity']['existingId'] ?? null) !== null
                    ? $this->factory->findProgram($name, $department['entity']['existingId'] ?? null)
                    : null;
                $node['program'] = $defaults;
                $node['entity'] = [
                    'name' => $existing?->name ?? $name,
                    'code' => $existing?->code ?? $this->factory->uniqueCode($defaults['degreeType'] . '-' . ($department['entity']['code'] ?? CategoryEntityFactory::codeBase($subject)), 'programs', 20),
                    'existingId' => $existing?->id,
                ];
                [$node['confidence'], $node['reason']] = [95, "Depth {$node['depth']} is a {$label} and '{$key}' matches the profile ({$defaults['programCategory']})."];
                if ($existing !== null) {
                    $node['reason'] .= " Will link to the existing program '{$existing->name}' ({$existing->code}).";
                }
                break;

            case 'LEVEL':
                $levelName = $captures === null ? null : StructureProfile::levelName($captures);
                $levelRow = Level::query()->where('name', $levelName ?? StructureProfile::normalizeName($node['name']))->first();
                $node['levelId'] = $levelRow?->id;
                $node['levelName'] = $levelRow?->name ?? $levelName;
                [$node['confidence'], $node['reason']] = match (true) {
                    $levelRow !== null && $levelName !== null => [95, "Depth {$node['depth']} is a {$label}; matched to Level '{$levelRow->name}'."],
                    $levelRow !== null => [85, "Name matches the existing Level '{$levelRow->name}'."],
                    $levelName !== null => [40, "No Level named '{$levelName}' exists — create it first or override."],
                    default => [30, "Depth {$node['depth']} should be a {$label}, but the name doesn't match the profile pattern."],
                };
                break;

            case 'SEMESTER':
                $term = StructureProfile::termNumber($node['name']);
                $node['termNumber'] = $term;
                [$node['confidence'], $node['reason']] = match (true) {
                    $captures === null => [30, "Depth {$node['depth']} should be a {$label}, but the name doesn't match the profile pattern."],
                    $term === null => [30, "Can't tell which semester (1st, 2nd, 3rd) this is from its name."],
                    default => [95, "Depth {$node['depth']} is a {$label}; term {$term}."],
                };
                break;
        }

        if ($shiftedFrom !== null && $node['confidence'] >= self::CONFIDENCE_THRESHOLD) {
            $detail = match ($type) {
                'LEVEL' => " ('{$node['levelName']}')",
                'SEMESTER' => " (term {$node['termNumber']})",
                default => '',
            };
            $node['confidence'] = min($node['confidence'], 85);
            $node['reason'] = "Named like a {$label}{$detail}, though depth {$node['depth']} is a {$shiftedFrom} in the profile.";
        }

        return $node;
    }

    // ------------------------------------------------------------------
    // Apply
    // ------------------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $overrides Per-category admin corrections, keyed by moodleId (see ApplyAutoMapRequest).
     */
    public function apply(string $previewId, array $overrides, User $admin): array
    {
        $this->assertFeatureEnabled();

        $preview = MoodleSyncReconcilePreview::query()->find($previewId);
        abort_if($preview === null || $preview->module !== self::MODULE, Response::HTTP_NOT_FOUND, 'PREVIEW_NOT_FOUND');
        abort_if($preview->isApplied(), Response::HTTP_CONFLICT, 'PREVIEW_ALREADY_APPLIED');
        abort_if($preview->isExpired(), Response::HTTP_CONFLICT, 'PREVIEW_EXPIRED: This preview expired. Run a new preview.');

        $majorProgram = MajorProgram::query()->findOrFail($preview->changes['majorProgramId']);
        $rootId = (int) $preview->changes['rootMoodleCategoryId'];
        [, $freshHash] = $this->snapshot($rootId, $this->profileFor($majorProgram));
        abort_if($freshHash !== $preview->moodle_hash, Response::HTTP_CONFLICT, 'PREVIEW_STALE: Moodle or the structure profile changed since this preview was generated. Run a new preview.');

        $overrides = collect($overrides)->keyBy(fn ($o) => (int) $o['moodleId']);
        $rootUnitId = MoodleSyncCategory::query()->where('moodle_category_id', $rootId)->value('academic_unit_id');
        $this->factory->resetReservations();

        $results = [];
        $idnumbers = [];

        DB::transaction(function () use ($preview, $overrides, $rootUnitId, $majorProgram, &$results, &$idnumbers) {
            foreach ($preview->changes['nodes'] as $node) {
                if ($node['action'] !== 'MAP') {
                    continue;
                }

                $result = $this->applyNode($node, $overrides->get($node['moodleId']), $rootUnitId, $majorProgram->id);
                $results[] = $result;
                if ($result['result'] === 'APPLIED') {
                    $idnumbers[] = ['id' => $node['moodleId'], 'idnumber' => "unit:{$result['academicUnitId']}"];
                }
            }
        });

        // After commit, like resolve: the portal is the source of truth; a failed
        // write only means the next pull will re-flag these for mapping.
        $idnumberError = null;
        if ($idnumbers !== []) {
            try {
                $this->api->updateCategories($idnumbers);
            } catch (Throwable $e) {
                $idnumberError = $e->getMessage();
                Log::warning('Auto-map could not write idnumbers back to Moodle', ['previewId' => $preview->id, 'error' => $idnumberError]);
            }
        }

        $preview->update(['applied_at' => now()]);

        $counts = collect($results)->countBy('result')->all();
        $summary = ['applied' => $counts['APPLIED'] ?? 0, 'skipped' => $counts['SKIPPED'] ?? 0, 'failed' => $counts['FAILED'] ?? 0];
        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncReconcilePreview', 'entityId' => 0, 'newValues' => ['module' => self::MODULE, 'direction' => 'AUTO_MAP_APPLY', 'majorProgramId' => $majorProgram->id, 'summary' => $summary]]);
        Log::info('Category auto-map applied', ['previewId' => $preview->id] + $summary);

        return [
            'previewId' => $preview->id,
            'summary' => $summary,
            'idnumbersWritten' => $idnumberError === null ? count($idnumbers) : 0,
            'idnumberError' => $idnumberError,
            'nodes' => $results,
        ];
    }

    /**
     * Applies one category. Runs in its own savepoint, so a failure (e.g. a
     * code taken since the preview) rolls back only this category and is
     * reported, while the rest of the tree still applies.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $override
     */
    private function applyNode(array $node, ?array $override, ?int $rootUnitId, int $majorProgramId): array
    {
        $report = fn (string $result, string $reason, array $extra = []) => array_merge(['moodleId' => $node['moodleId'], 'name' => $node['name'], 'result' => $result, 'reason' => $reason], $extra);

        if ($override['skip'] ?? false) {
            return $report('SKIPPED', 'Skipped by admin.');
        }

        $overridden = $override !== null && array_diff(array_keys($override), ['moodleId', 'skip']) !== [];
        $confidence = $overridden ? 100 : $node['confidence'];
        if ($confidence < self::CONFIDENCE_THRESHOLD) {
            return $report('SKIPPED', "Confidence {$confidence} is below " . self::CONFIDENCE_THRESHOLD . ". {$node['reason']}");
        }

        $mapping = MoodleSyncCategory::query()->with('academicUnit')->find($node['mappingId']);
        if ($mapping === null || ! $mapping->needs_mapping) {
            return $report('SKIPPED', 'Already mapped since the preview was generated.');
        }

        $parentUnitId = $rootUnitId;
        if ($node['parentMoodleId'] !== null) {
            $parentMapping = MoodleSyncCategory::query()->where('moodle_category_id', $node['parentMoodleId'])->first();
            if ($parentMapping === null || $parentMapping->needs_mapping) {
                return $report('SKIPPED', 'Its parent category is not mapped.');
            }
            $parentUnitId = $parentMapping->academic_unit_id;
        }

        $type = $override['typeCode'] ?? $node['typeCode'];
        $name = $override['name'] ?? ($type === $node['typeCode'] ? ($node['entity']['name'] ?? null) : null) ?? CategoryEntityFactory::cleanName($node['name']);
        $code = $override['code'] ?? ($type === $node['typeCode'] ? ($node['entity']['code'] ?? null) : null);
        $ancestors = $this->factory->ancestorEntityIds($parentUnitId);

        try {
            return DB::transaction(function () use ($node, $override, $mapping, $type, $name, $code, $parentUnitId, $ancestors, $majorProgramId, $report) {
                [$link, $entityId, $unitName] = match ($type) {
                    'FACULTY' => (function () use ($name, $code, $majorProgramId) {
                        $f = $this->factory->faculty(['name' => $name, 'code' => $code], $majorProgramId);

                        return [['faculty_id' => $f->id], $f->id, $f->name];
                    })(),
                    'DEPARTMENT' => (function () use ($name, $code, $ancestors, $majorProgramId, $parentUnitId) {
                        $d = $this->factory->department(['name' => $name, 'code' => $code], $ancestors['facultyId'], $majorProgramId, $parentUnitId);

                        return [['department_id' => $d->id], $d->id, $d->name];
                    })(),
                    'PROGRAM' => (function () use ($node, $override, $name, $code, $ancestors, $majorProgramId, $parentUnitId) {
                        $spec = array_merge($node['program'] ?? [], array_intersect_key($override ?? [], array_flip(['programCategory', 'degreeType', 'durationYears', 'minCreditUnits'])));
                        foreach (['programCategory', 'degreeType', 'durationYears', 'minCreditUnits'] as $field) {
                            if (! isset($spec[$field])) {
                                throw new \RuntimeException("Program needs '{$field}' — set it in the override.");
                            }
                        }
                        $p = $this->factory->program(['name' => $name, 'code' => $code] + $spec, $ancestors['departmentId'], $majorProgramId, $parentUnitId);

                        return [['program_id' => $p->id], $p->id, $p->name];
                    })(),
                    'LEVEL' => (function () use ($node, $override) {
                        $levelId = $override['levelId'] ?? $node['levelId'] ?? null;
                        $level = $levelId === null ? null : Level::query()->find($levelId);
                        if ($level === null) {
                            throw new \RuntimeException('No Level to link — pass levelId in the override.');
                        }

                        return [['level_id' => $level->id], $level->id, CategoryEntityFactory::cleanName($node['name'])];
                    })(),
                    'SEMESTER' => (function () use ($node, $override) {
                        $term = $override['termNumber'] ?? $node['termNumber'] ?? null;
                        if ($term === null) {
                            throw new \RuntimeException('No term number — pass termNumber (1, 2 or 3) in the override.');
                        }

                        return [['term_number' => (int) $term, 'semester_id' => null], null, CategoryEntityFactory::cleanName($node['name'])];
                    })(),
                };

                $unit = $this->factory->bindUnit($mapping, $type, $link, $unitName, $parentUnitId);
                $mapping->update(['needs_mapping' => false, 'sync_error' => null]);

                return $report('APPLIED', $override !== null ? 'Applied with admin override.' : $node['reason'], ['typeCode' => $type, 'academicUnitId' => $unit->id, 'entityId' => $entityId]);
            });
        } catch (Throwable $e) {
            return $report('FAILED', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** Server-side gate for the "Moodle Category Auto-Map" feature flag (default OFF). */
    private function assertFeatureEnabled(): void
    {
        $enabled = FeatureFlag::query()->where('feature', self::FEATURE_KEY)->value('enabled')
            ?? FeatureRegistry::query()->where('key', self::FEATURE_KEY)->value('default_enabled')
            ?? false;

        abort_unless((bool) $enabled, Response::HTTP_FORBIDDEN, 'FEATURE_DISABLED: Turn on "Moodle Category Auto-Map" in Feature Flags first.');
    }

    private function profileFor(MajorProgram $majorProgram): StructureProfile
    {
        try {
            return StructureProfile::fromArray($majorProgram->structure_profile);
        } catch (\InvalidArgumentException $e) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, "STRUCTURE_PROFILE_MISSING: {$majorProgram->name} needs a valid structure profile before auto-map. {$e->getMessage()}");
        }
    }

    /** The major program's root Moodle category: moodle_root_category_id, else the category already mapped to the major program itself. */
    private function rootCategoryId(MajorProgram $majorProgram): int
    {
        $rootId = $majorProgram->moodle_root_category_id
            ?? MoodleSyncCategory::query()->whereHas('academicUnit', fn ($q) => $q->where('major_program_id', $majorProgram->id))->value('moodle_category_id');

        abort_if($rootId === null, Response::HTTP_UNPROCESSABLE_ENTITY, "ROOT_CATEGORY_NOT_SET: Set {$majorProgram->name}'s moodleRootCategoryId, or resolve its root Moodle category to the major program first.");

        return (int) $rootId;
    }

    /**
     * Live Moodle categories under the root (depth added as `_depth`, sorted
     * parents-first) plus a hash of everything the preview depends on —
     * Moodle's tree, the local mapping state and the profile — so apply can
     * refuse a stale preview.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: string}
     */
    private function snapshot(int $rootId, StructureProfile $profile): array
    {
        $live = [];
        // Course groups (2026-11-28, e.g. General Studies) are not academic structure.
        $groupCategoryIds = \App\Modules\Course\Services\CourseGroupService::categoryIds();
        foreach ($this->api->getCategories() as $category) {
            $path = array_values(array_filter(explode('/', (string) ($category['path'] ?? ''))));
            $rootAt = array_search((string) $rootId, $path, true);
            if ($rootAt === false || (int) $category['id'] === $rootId) {
                continue;
            }
            if (array_intersect(array_map('intval', $path), $groupCategoryIds) !== []) {
                continue;
            }
            $category['_depth'] = count($path) - 1 - $rootAt;
            $live[(int) $category['id']] = $category;
        }
        uasort($live, fn ($a, $b) => [$a['_depth'], $a['sortorder'] ?? 0, $a['id']] <=> [$b['_depth'], $b['sortorder'] ?? 0, $b['id']]);

        $local = MoodleSyncCategory::query()->whereIn('moodle_category_id', array_keys($live))->orderBy('moodle_category_id')
            ->get(['moodle_category_id', 'academic_unit_id', 'needs_mapping'])->toArray();
        $moodle = array_map(fn ($c) => [$c['id'], $c['name'], $c['parent'] ?? 0, $c['idnumber'] ?? '', (int) ($c['visible'] ?? 1)], array_values($live));

        return [$live, hash('sha256', json_encode([$moodle, $local, $profile->toArray()]))];
    }

    /** Nearest ancestor node (including $start) of a type. */
    private function nearest(?array $start, array $nodes, string $typeCode): ?array
    {
        $node = $start;
        while ($node !== null) {
            if ($node['typeCode'] === $typeCode) {
                return $node;
            }
            $node = $node['parentMoodleId'] === null ? null : ($nodes[$node['parentMoodleId']] ?? null);
        }

        return null;
    }

    /** @return array{name: string|null, code: string|null, existingId: int|null} */
    private function existingEntity(MoodleSyncCategory $mapping): array
    {
        $entity = $mapping->academicUnit?->department ?? $mapping->academicUnit?->faculty;

        return ['name' => $entity?->name ?? $mapping->academicUnit?->name, 'code' => $entity?->code, 'existingId' => $entity?->id];
    }

    /** @param list<array<string, mixed>> $nodes */
    private function summarize(array $nodes): array
    {
        $byAction = collect($nodes)->countBy('action')->all();

        return [
            'total' => count($nodes),
            'willApply' => collect($nodes)->where('willApply', true)->count(),
            'needsReview' => collect($nodes)->where('action', 'MAP')->where('willApply', false)->count(),
            'alreadyMapped' => $byAction['ALREADY_MAPPED'] ?? 0,
            'notPulled' => $byAction['NOT_PULLED'] ?? 0,
            'beyondProfile' => $byAction['BEYOND_PROFILE'] ?? 0,
            'hidden' => collect($nodes)->where('hidden', true)->count(),
        ];
    }
}
