<?php

namespace App\Modules\StructureDeletion;

use App\Modules\StructureDeletion\Exceptions\StructureDeletionException;
use App\Modules\StructureDeletion\Support\Subject;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Smart delete — per-type subject resolution (name, code, confirmation
 * text, mirror nodes, blocked reasons) and the reassign-target options
 * query. API_CONTRACT.md "Subject types".
 */
final class SubjectResolver
{
    /**
     * table, name column, code column, academic_units mirror column, label
     * used in messages.
     *
     * @var array<string, array{table: string, name: string, code: string|null, mirror: string|null, label: string}>
     */
    public const TYPES = [
        'major_program' => ['table' => 'major_programs', 'name' => 'name', 'code' => 'code', 'mirror' => 'major_program_id', 'label' => 'major programme'],
        'faculty' => ['table' => 'faculties', 'name' => 'name', 'code' => 'code', 'mirror' => 'faculty_id', 'label' => 'faculty'],
        'department' => ['table' => 'departments', 'name' => 'name', 'code' => 'code', 'mirror' => 'department_id', 'label' => 'department'],
        'program' => ['table' => 'programs', 'name' => 'name', 'code' => 'code', 'mirror' => 'program_id', 'label' => 'programme'],
        'level' => ['table' => 'levels', 'name' => 'name', 'code' => null, 'mirror' => 'level_id', 'label' => 'level'],
        'cohort' => ['table' => 'cohorts', 'name' => 'name', 'code' => 'code', 'mirror' => null, 'label' => 'cohort'],
        'academic_unit' => ['table' => 'academic_units', 'name' => 'name', 'code' => null, 'mirror' => null, 'label' => 'structure node'],
        'academic_unit_type' => ['table' => 'academic_unit_types', 'name' => 'label', 'code' => 'code', 'mirror' => null, 'label' => 'structure type'],
    ];

    /** academic_units columns that make a node a mirror of a real record => what to delete instead. */
    public const UNIT_MIRROR_COLUMNS = [
        'major_program_id' => 'major programme',
        'faculty_id' => 'faculty',
        'department_id' => 'department',
        'program_id' => 'programme',
        'level_id' => 'level',
        'semester_id' => 'semester',
    ];

    /** Type codes the portal itself looks up by code (mirror service, Moodle sync, auto-map). */
    public const BUILT_IN_UNIT_TYPE_CODES = ['FACULTY', 'DEPARTMENT', 'PROGRAM', 'LEVEL', 'SEMESTER', 'MAJOR_PROGRAM', 'UNMAPPED'];

    public const OPTIONS_LIMIT = 500;

    public static function isKnownType(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    /** @param bool $lock lockForUpdate the subject row (used inside the delete transaction) */
    public function resolve(string $type, int $id, bool $lock = false): Subject
    {
        if (! self::isKnownType($type)) {
            throw StructureDeletionException::make('NOT_FOUND', "Unknown structure type \"$type\".", ['type' => $type], Response::HTTP_NOT_FOUND);
        }
        $cfg = self::TYPES[$type];

        $query = DB::table($cfg['table'])->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null) {
            throw StructureDeletionException::make('NOT_FOUND', "No {$cfg['label']} with id $id.", ['type' => $type, 'id' => $id], Response::HTTP_NOT_FOUND);
        }
        $row = (array) $row;

        $mirrorIds = $cfg['mirror'] === null ? [] : DB::table('academic_units')->where($cfg['mirror'], $id)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();

        $facts = [];
        $blocked = null;

        switch ($type) {
            case 'academic_unit':
                foreach (self::UNIT_MIRROR_COLUMNS as $col => $entity) {
                    if (($row[$col] ?? null) !== null) {
                        $blocked = "This structure node mirrors a $entity. Delete the $entity instead.";
                        break;
                    }
                }
                $facts['parentId'] = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
                $facts['descendantIds'] = $this->unitDescendants([$id]);
                break;
            case 'academic_unit_type':
                if (in_array(strtoupper((string) $row['code']), self::BUILT_IN_UNIT_TYPE_CODES, true)) {
                    $blocked = "\"{$row['code']}\" is a built-in structure type the portal relies on; it can't be deleted.";
                }
                break;
            case 'cohort':
                $facts['programId'] = (int) $row['program_id'];
                break;
            case 'program':
                $stepIds = DB::table('admission_step_definitions')->where('program_id', $id)->pluck('id');
                $facts['stepsHaveProgress'] = $stepIds->isNotEmpty()
                    && DB::table('admission_stage_progress')->whereIn('step_id', $stepIds)->exists();
                break;
        }

        return new Subject(
            type: $type,
            id: $id,
            table: $cfg['table'],
            name: trim((string) $row[$cfg['name']]),
            code: $cfg['code'] !== null && $row[$cfg['code']] !== null ? (string) $row[$cfg['code']] : null,
            row: $row,
            mirrorIds: $mirrorIds,
            blockedReason: $blocked,
            facts: $facts,
        );
    }

    /**
     * Records of $targetType a group may be reassigned to — every other
     * record, active first (API_CONTRACT.md `options`), except: never the
     * subject; for units never the subject's own descendants; for cohorts
     * only cohorts of the same programme (moving a student to another
     * programme's cohort would contradict their programme).
     */
    public function optionsQuery(string $targetType, Subject $subject): Builder
    {
        $cfg = self::TYPES[$targetType];
        $nameCol = $cfg['name'];
        $q = DB::table($cfg['table'])->select('id')->selectRaw("`$nameCol` as name");
        $cfg['code'] !== null ? $q->addSelect($cfg['code'] . ' as code') : $q->selectRaw('NULL as code');

        if ($targetType === $subject->type) {
            $q->where('id', '!=', $subject->id);
        }

        switch ($targetType) {
            case 'major_program':
            case 'faculty':
            case 'department':
            case 'program':
            case 'academic_unit':
                $q->orderByDesc('is_active');
                break;
            case 'cohort':
                $q->orderByRaw("status IN ('CLOSED', 'CERTIFIED', 'CANCELLED')");
                if ($subject->type === 'cohort') {
                    $q->where('program_id', $subject->fact('programId'));
                }
                break;
            case 'level':
                $q->orderBy('numeric_value');
                break;
        }

        if ($targetType === 'academic_unit' && $subject->type === 'academic_unit') {
            $exclude = $subject->fact('descendantIds', []);
            if ($exclude !== []) {
                $q->whereNotIn('id', $exclude);
            }
        }

        return $q->orderBy($nameCol)->orderBy('id');
    }

    /** @return list<array{id: int, name: string, code: string|null}> */
    public function options(string $targetType, Subject $subject): array
    {
        return $this->optionsQuery($targetType, $subject)->limit(self::OPTIONS_LIMIT)->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name, 'code' => $r->code !== null ? (string) $r->code : null])
            ->all();
    }

    /** The option row for $targetId, or null when it isn't a valid target. @return array{id: int, name: string, code: string|null}|null */
    public function findOption(string $targetType, Subject $subject, int $targetId): ?array
    {
        $r = $this->optionsQuery($targetType, $subject)->where('id', $targetId)->first();

        return $r === null ? null : ['id' => (int) $r->id, 'name' => (string) $r->name, 'code' => $r->code !== null ? (string) $r->code : null];
    }

    /** @param list<int> $roots @return list<int> every unit below $roots (roots excluded) */
    public function unitDescendants(array $roots): array
    {
        $seen = [];
        $frontier = $roots;
        while ($frontier !== []) {
            $children = DB::table('academic_units')->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($v) => (int) $v)->all();
            $frontier = array_values(array_diff($children, $seen, $roots));
            $seen = array_merge($seen, $frontier);
        }

        return $seen;
    }
}
