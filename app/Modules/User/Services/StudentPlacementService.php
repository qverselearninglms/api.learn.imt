<?php

namespace App\Modules\User\Services;

use App\Models\User\Student;
use App\Modules\Academic\Services\ActiveTermResolver;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a student belongs (2026-11-26): level, admission session, programme,
 * entry mode, mode of study, status, matric and old reg number - one place to
 * see and correct it, one student at a time or from a CSV. The current
 * session and semester follow from these (ActiveTermResolver).
 */
class StudentPlacementService
{
    public const FIELDS = ['levelNumber', 'entrySessionId', 'programId', 'entryMode', 'modeOfStudy', 'status', 'matricNumber', 'oldRegNumber'];

    public const ENTRY_MODES = ['UTME', 'DIRECT_ENTRY', 'TRANSFER'];

    public const MODES = ['FULL_TIME', 'PART_TIME', 'SANDWICH', 'DISTANCE'];

    public const STATUSES = ['ACTIVE', 'GRADUATED', 'WITHDRAWN', 'SUSPENDED', 'RUSTICATED', 'DEFERRED'];

    public function __construct(
        private readonly ActiveTermResolver $terms,
        private readonly AuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function show(Student $student): array
    {
        $student->refresh()->load(['user', 'program']);
        $source = $this->terms->entrySessionSource($student);
        $term = $this->terms->studentTerm($student);
        $entry = $source['sessionId'] !== null ? DB::table('academic_sessions')->where('id', $source['sessionId'])->first(['id', 'name']) : null;

        return [
            'studentId' => $student->id,
            'userId' => $student->user_id,
            'name' => trim(($student->user?->first_name ?? '').' '.($student->user?->last_name ?? '')),
            'email' => $student->user?->email,
            'matricNumber' => $student->matric_number,
            'oldRegNumber' => $student->old_reg_number,
            'programId' => $student->program_id,
            'programName' => $student->program?->name,
            'majorProgramId' => $student->program?->major_program_id,
            'levelNumber' => $student->current_level_id !== null ? (int) DB::table('levels')->where('id', $student->current_level_id)->value('numeric_value') : null,
            'entryMode' => $student->entry_mode,
            'modeOfStudy' => $student->mode_of_study,
            'status' => $student->status,
            'admissionSession' => $entry ? ['id' => (int) $entry->id, 'name' => $entry->name, 'source' => $source['source']] : null,
            'admissionSessionSetByAdmin' => $student->getAttribute('entry_session_id') !== null,
            'currentTerm' => [
                'session' => $term['session'] ? ['id' => $term['session']->id, 'name' => $term['session']->name] : null,
                'semester' => $term['semester'] ? ['id' => $term['semester']->id, 'name' => $term['semester']->name] : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes  any of FIELDS; entrySessionId null = back to the admission's own session
     * @return array<string, array{from: mixed, to: mixed}> what changed
     */
    public function update(Student $student, array $changes, string $reason, int $actorId): array
    {
        $before = $this->show($student);
        $attrs = $this->attributes($student, $changes);
        if ($attrs === []) {
            return [];
        }
        DB::transaction(fn () => DB::table('students')->where('id', $student->id)->update($attrs + ['updated_at' => now()]));
        $after = $this->show($student);
        $diff = [];
        foreach (['levelNumber', 'programId', 'entryMode', 'modeOfStudy', 'status', 'matricNumber', 'oldRegNumber'] as $f) {
            if ($before[$f] !== $after[$f]) {
                $diff[$f] = ['from' => $before[$f], 'to' => $after[$f]];
            }
        }
        if (($before['admissionSession']['id'] ?? null) !== ($after['admissionSession']['id'] ?? null) || $before['admissionSessionSetByAdmin'] !== $after['admissionSessionSetByAdmin']) {
            $diff['admissionSession'] = ['from' => $before['admissionSession']['name'] ?? null, 'to' => $after['admissionSession']['name'] ?? null];
        }
        $this->audit->log(['userId' => $actorId, 'action' => 'UPDATE_PLACEMENT', 'entityType' => 'Student', 'entityId' => $student->id,
            'oldValues' => array_map(fn ($d) => $d['from'], $diff), 'newValues' => array_map(fn ($d) => $d['to'], $diff) + ['reason' => $reason]]);

        return $diff;
    }

    /**
     * A CSV of placements: one row per student, found by matric number, email
     * or old reg number; empty cells change nothing. Preview first (apply =
     * false), then apply the rows without errors.
     *
     * @param  callable(?int): bool  $inScope  whether the actor covers a major program
     * @return array{rows: list<array<string, mixed>>, summary: array{rows: int, changes: int, errors: int, applied: int}}
     */
    public function import(UploadedFile $file, bool $apply, string $reason, int $actorId, callable $inScope): array
    {
        $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', (string) file_get_contents($file->getRealPath())), fn ($l) => trim($l) !== ''));
        abort_if(count($lines) < 2, Response::HTTP_UNPROCESSABLE_ENTITY, 'The file has no rows.');
        $header = array_map(fn ($h) => Str::snake(Str::lower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h)))), str_getcsv($lines[0]));
        abort_unless(in_array('student', $header, true), Response::HTTP_UNPROCESSABLE_ENTITY, 'The first column must be "student" (matric number, email or old reg number).');

        $rows = [];
        $applied = 0;
        foreach (array_slice($lines, 1) as $i => $line) {
            $cells = array_combine($header, array_pad(array_slice(str_getcsv($line), 0, count($header)), count($header), ''));
            $cells = array_map(fn ($v) => trim((string) $v), $cells);
            $row = ['row' => $i + 2, 'student' => $cells['student'], 'studentId' => null, 'name' => null, 'changes' => [], 'errors' => []];

            $student = $this->find($cells['student']);
            if ($student === null) {
                $row['errors'][] = "No student matches \"{$cells['student']}\".";
                $rows[] = $row;

                continue;
            }
            $student->loadMissing(['user', 'program']);
            $row['studentId'] = $student->id;
            $row['name'] = trim(($student->user?->first_name ?? '').' '.($student->user?->last_name ?? ''));
            if (! $inScope($student->program?->major_program_id)) {
                $row['errors'][] = 'This student is outside your major programmes.';
                $rows[] = $row;

                continue;
            }

            try {
                $changes = $this->changesFromCells($cells, $student, $inScope);
                $attrs = $this->attributes($student, $changes);
                $current = $this->show($student);
                foreach ($changes as $f => $v) {
                    $from = $f === 'entrySessionId' ? ($current['admissionSession']['name'] ?? null) : ($current[$f] ?? null);
                    $to = $f === 'entrySessionId' ? DB::table('academic_sessions')->where('id', $v)->value('name') : $v;
                    if ((string) $from !== (string) $to) {
                        $row['changes'][$f === 'entrySessionId' ? 'admissionSession' : $f] = ['from' => $from, 'to' => $to];
                    }
                }
                if ($apply && $row['changes'] !== [] && $attrs !== []) {
                    $this->update($student, $changes, $reason, $actorId);
                    $applied++;
                }
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $row['errors'][] = $e->getMessage();
            }
            $rows[] = $row;
        }

        return ['rows' => $rows, 'summary' => [
            'rows' => count($rows),
            'changes' => count(array_filter($rows, fn ($r) => $r['changes'] !== [] && $r['errors'] === [])),
            'errors' => count(array_filter($rows, fn ($r) => $r['errors'] !== [])),
            'applied' => $applied,
        ]];
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> students columns to write */
    private function attributes(Student $student, array $c): array
    {
        $a = [];
        if (array_key_exists('levelNumber', $c) && $c['levelNumber'] !== null) {
            $id = DB::table('levels')->where('numeric_value', (int) $c['levelNumber'])->value('id');
            abort_if($id === null, Response::HTTP_UNPROCESSABLE_ENTITY, "There is no {$c['levelNumber']} level.");
            $a['current_level_id'] = $id;
        }
        if (array_key_exists('entrySessionId', $c)) {
            abort_if($c['entrySessionId'] !== null && ! DB::table('academic_sessions')->where('id', $c['entrySessionId'])->exists(), Response::HTTP_UNPROCESSABLE_ENTITY, 'That session does not exist.');
            $a['entry_session_id'] = $c['entrySessionId'];
        }
        if (! empty($c['programId'])) {
            abort_unless(DB::table('programs')->where('id', $c['programId'])->exists(), Response::HTTP_UNPROCESSABLE_ENTITY, 'That programme does not exist.');
            $a['program_id'] = (int) $c['programId'];
        }
        foreach (['entryMode' => ['entry_mode', self::ENTRY_MODES], 'modeOfStudy' => ['mode_of_study', self::MODES], 'status' => ['status', self::STATUSES]] as $f => [$col, $allowed]) {
            if (! empty($c[$f])) {
                $v = Str::upper(str_replace([' ', '-'], '_', (string) $c[$f]));
                abort_unless(in_array($v, $allowed, true), Response::HTTP_UNPROCESSABLE_ENTITY, "$f must be one of ".implode(', ', $allowed).'.');
                $a[$col] = $v;
            }
        }
        if (! empty($c['matricNumber'])) {
            $m = trim((string) $c['matricNumber']);
            abort_if(DB::table('students')->where('matric_number', $m)->where('id', '!=', $student->id)->exists(), Response::HTTP_UNPROCESSABLE_ENTITY, "Matric number $m is already someone else's.");
            $a['matric_number'] = $m;
        }
        if (array_key_exists('oldRegNumber', $c)) {
            $a['old_reg_number'] = $c['oldRegNumber'] !== null && trim((string) $c['oldRegNumber']) !== '' ? trim((string) $c['oldRegNumber']) : null;
        }

        return $a;
    }

    /** @return array<string, mixed> */
    private function changesFromCells(array $cells, Student $student, callable $inScope): array
    {
        $c = [];
        if (($v = $cells['level'] ?? '') !== '') {
            abort_unless(ctype_digit(preg_replace('/\D/', '', $v)) && preg_replace('/\D/', '', $v) !== '', Response::HTTP_UNPROCESSABLE_ENTITY, "Level \"$v\" is not a number.");
            $c['levelNumber'] = (int) preg_replace('/\D/', '', $v);
        }
        if (($v = $cells['admission_session'] ?? '') !== '') {
            $name = \App\Modules\LegacyMigration\Support\LegacyValues::session($v) ?? $v;
            $mp = $student->program?->major_program_id;
            $rows = DB::table('academic_sessions')->where('name', $name)
                ->when($mp !== null, fn ($q) => $q->where(fn ($w) => $w->where('major_program_id', $mp)->orWhereNull('major_program_id')))->get(['id', 'major_program_id']);
            $s = $rows->firstWhere('major_program_id', $mp) ?? $rows->first();
            abort_if($s === null, Response::HTTP_UNPROCESSABLE_ENTITY, "No session called \"$v\".");
            $c['entrySessionId'] = (int) $s->id;
        }
        if (($v = $cells['programme'] ?? $cells['program'] ?? '') !== '') {
            $p = DB::table('programs')->whereRaw('LOWER(code) = ?', [Str::lower($v)])->orWhereRaw('LOWER(name) = ?', [Str::lower($v)])->first(['id', 'major_program_id']);
            abort_if($p === null, Response::HTTP_UNPROCESSABLE_ENTITY, "No programme \"$v\".");
            abort_unless($inScope($p->major_program_id !== null ? (int) $p->major_program_id : null), Response::HTTP_UNPROCESSABLE_ENTITY, "Programme \"$v\" is outside your major programmes.");
            $c['programId'] = (int) $p->id;
        }
        foreach (['entry_mode' => 'entryMode', 'mode_of_study' => 'modeOfStudy', 'status' => 'status', 'matric_number' => 'matricNumber', 'old_reg_number' => 'oldRegNumber'] as $col => $f) {
            if (($cells[$col] ?? '') !== '') {
                $c[$f] = $cells[$col];
            }
        }

        return $c;
    }

    private function find(string $key): ?Student
    {
        if ($key === '') {
            return null;
        }
        $k = Str::lower($key);

        return Student::query()->whereRaw('LOWER(matric_number) = ?', [$k])->first()
            ?? Student::query()->whereRaw('LOWER(old_reg_number) = ?', [$k])->first()
            ?? Student::query()->whereHas('user', fn ($q) => $q->whereRaw('LOWER(email) = ?', [$k]))->first();
    }
}
