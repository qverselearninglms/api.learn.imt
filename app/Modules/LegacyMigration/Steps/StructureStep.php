<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 2 - faculties, departments, levels, sessions, semesters, programmes.
 * Existing rows are reused (matched by code or name), never duplicated.
 * Sessions are created INACTIVE: which session is current stays the
 * admins' decision (Academic Calendar), the import never flips it.
 */
class StructureStep extends Step
{
    public function key(): string
    {
        return 'structure';
    }

    public function title(): string
    {
        return 'Academic structure';
    }

    public function description(): string
    {
        return 'Creates faculties, departments, levels, academic sessions with their two semesters, and one programme per department and programme type (BSc, PGD, MSc, PhD). Reuses anything that already exists with the same code or name. Does not change which session is active.';
    }

    public function legacyTables(): array
    {
        return ['faculties', 'departments'];
    }

    public function entities(): array
    {
        return ['faculty', 'department', 'level', 'academic_session', 'semester', 'program'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        $majorProgramId = $lookups->majorProgramId();

        $this->eachLegacy($ctx, 'faculties', fn ($f) => $ctx->atomic('faculty', 'faculties', $f->id, function () use ($ctx, $f, $majorProgramId) {
            if ($ctx->mapGet('faculties', $f->id, 'faculty') !== null) {
                $ctx->skip('faculty', 'Already migrated in an earlier run.');

                return;
            }
            $id = $this->findOrCreateUnit($ctx, 'faculties', $f->faculty_name, $f->faculty_code ?? null, [
                'major_program_id' => $majorProgramId,
            ], 'faculty');
            $ctx->mapPut('faculties', $f->id, 'faculty', 'faculties', $id);
        }), null, 'Faculties');

        $this->ensureDefaults($ctx, $lookups, $majorProgramId);

        $this->eachLegacy($ctx, 'departments', fn ($d) => $ctx->atomic('department', 'departments', $d->id, function () use ($ctx, $d, $majorProgramId) {
            if ($ctx->mapGet('departments', $d->id, 'department') !== null) {
                $ctx->skip('department', 'Already migrated in an earlier run.');

                return;
            }
            $facultyId = $ctx->mapGet('faculties', $d->faculty_id, 'faculty') ?? $ctx->mapGet('default', 'faculty', 'faculty');
            if ($facultyId === null) {
                $ctx->warning('FACULTY_NOT_FOUND', 'department', 'departments', $d->id, "Department \"{$d->department_name}\" points at faculty #{$d->faculty_id}, which does not exist. It goes under the default ODL faculty.");
                $facultyId = $this->defaultFaculty($ctx, $majorProgramId);
            }
            $id = $this->findOrCreateUnit($ctx, 'departments', $d->department_name, $d->department_code ?? null, [
                'faculty_id' => $facultyId,
                'major_program_id' => $majorProgramId,
            ], 'department');
            $ctx->mapPut('departments', $d->id, 'department', 'departments', $id);
        }), null, 'Departments');

        $this->levels($ctx, $lookups);
        $this->sessions($ctx, $lookups);
        $this->programs($ctx, $lookups, $majorProgramId);
    }

    // ------------------------------------------------------------------ units

    /** Reuse a faculty/department with the same code or name, else create one with a unique code. */
    private function findOrCreateUnit(RunContext $ctx, string $table, string $name, ?string $code, array $extra, string $entity): int
    {
        $name = trim($name);
        $code = $code !== null && trim($code) !== '' ? Str::upper(substr(preg_replace('/[^A-Za-z0-9]/', '', $code), 0, 10)) : null;

        $existing = DB::table($table)->whereRaw('LOWER(name) = ?', [Str::lower($name)])->value('id');
        if ($existing === null && $code !== null) {
            $existing = DB::table($table)->where('code', $code)->whereRaw('LOWER(name) = ?', [Str::lower($name)])->value('id');
        }
        if ($existing !== null) {
            $ctx->skip($entity, 'One with the same name (or code and name) already exists; reused it.');
            $ctx->line("  reuse $entity \"$name\" (#$existing)");

            return (int) $existing;
        }

        $id = $ctx->insert($table, array_merge([
            'name' => mb_substr($name, 0, 200),
            'code' => $this->uniqueCode($table, $code ?? LegacyValues::codeFrom($name, 10), 10),
            'is_active' => true,
        ], $extra));
        $ctx->count($entity, 'created');

        return $id;
    }

    private function uniqueCode(string $table, string $code, int $max): string
    {
        $code = Str::upper(substr($code, 0, $max)) ?: 'X';
        $candidate = $code;
        $n = 2;
        while (DB::table($table)->where('code', $candidate)->exists()) {
            $suffix = (string) $n++;
            $candidate = substr($code, 0, $max - strlen($suffix)) . $suffix;
        }

        return $candidate;
    }

    private function ensureDefaults(RunContext $ctx, Lookups $lookups, ?int $majorProgramId): void
    {
        $needs = 0;
        foreach (['application_payments', 'users'] as $table) {
            $needs += $ctx->legacy->table($table)->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', 0)
                    ->orWhereNotIn('department_id', $ctx->legacy->table('departments')->select('id')))
                ->count();
        }
        if ($needs === 0 || $ctx->mapGet('default', 'department', 'department') !== null) {
            return;
        }

        $ctx->info('DEFAULT_DEPARTMENT', 'department', null, null, "$needs people have no (valid) department. They go into the \"ODL General Studies\" department; move them later if needed.", ['people' => $needs]);
        $facultyId = $this->defaultFaculty($ctx, $majorProgramId);
        $defaults = config('legacy_migration.defaults');
        $id = $this->findOrCreateUnit($ctx, 'departments', 'ODL General Studies', $defaults['department_code'], [
            'faculty_id' => $facultyId,
            'major_program_id' => $majorProgramId,
        ], 'department');
        $ctx->mapPut('default', 'department', 'department', 'departments', $id);
        $lookups->forget('dept:');
    }

    private function defaultFaculty(RunContext $ctx, ?int $majorProgramId): int
    {
        if (($id = $ctx->mapGet('default', 'faculty', 'faculty')) !== null) {
            return $id;
        }
        $id = $this->findOrCreateUnit($ctx, 'faculties', 'Open and Distance Learning', config('legacy_migration.defaults.faculty_code'), [
            'major_program_id' => $majorProgramId,
        ], 'faculty');
        $ctx->mapPut('default', 'faculty', 'faculty', 'faculties', $id);

        return $id;
    }

    // ----------------------------------------------------------------- levels

    private function levels(RunContext $ctx, Lookups $lookups): void
    {
        $numbers = [100];
        foreach ([['application_payments', 'level'], ['users', 'level'], ['course_categories', 'level'], ['student_results', 'level']] as [$table, $col]) {
            if ($this->legacyHas($ctx, $table, $col)) {
                foreach ($ctx->legacy->table($table)->distinct()->pluck($col) as $v) {
                    if (($n = LegacyValues::level($v)) !== null) {
                        $numbers[] = $n;
                    }
                }
            }
        }
        $numbers = array_values(array_unique($numbers));
        sort($numbers);
        $ctx->line('Levels: ' . implode(', ', $numbers));

        foreach ($numbers as $n) {
            if ($lookups->levelId($n) !== null) {
                $ctx->skip('level', 'This level already exists.');
                continue;
            }
            $name = "$n Level";
            if (DB::table('levels')->where('name', $name)->exists()) {
                $ctx->error('LEVEL_NAME_TAKEN', 'level', null, $n, "A level named \"$name\" exists with a different numeric value. Fix it in Academic Structure, then re-run this step.");
                continue;
            }
            $id = $ctx->insert('levels', ['name' => $name, 'numeric_value' => $n]);
            $ctx->mapPut('level', (string) $n, 'level', 'levels', $id);
            $ctx->count('level', 'created');
            $lookups->forget("level:$n");
        }
    }

    // --------------------------------------------------------------- sessions

    private function sessions(RunContext $ctx, Lookups $lookups): void
    {
        $names = [];
        $current = $ctx->currentSession();
        if ($current !== null) {
            $names[] = $current;
        }
        $sources = [
            ['application_payments', 'academic_session'], ['application_payments', 'current_academic_session'],
            ['users', 'academic_session'], ['payment_logs', 'academic_session'], ['student_results', 'session'],
            ['tutor_course_assignment', 'academic_session'], ['academic_sessions', 'name'],
        ];
        foreach ($sources as [$table, $col]) {
            if ($this->legacyHas($ctx, $table, $col)) {
                foreach ($ctx->legacy->table($table)->distinct()->pluck($col) as $v) {
                    if (($s = LegacyValues::session($v)) !== null) {
                        $names[] = $s;
                    }
                }
            }
        }
        // Payments/enrolments with no session fall in the session of their date.
        if ($this->legacyHas($ctx, 'payment_logs')) {
            $min = $ctx->legacy->table('payment_logs')->min('created_at');
            $max = $ctx->legacy->table('payment_logs')->max('created_at');
            foreach ([$min, $max] as $d) {
                if (($s = Lookups::sessionForDate($d)) !== null) {
                    $names[] = $s;
                }
            }
        }
        $names = array_values(array_unique($names));
        sort($names);
        $ctx->line('Sessions: ' . implode(', ', $names));

        foreach ($names as $name) {
            $start = (int) substr($name, 0, 4);
            $sessionId = $lookups->sessionId($name);
            if ($sessionId === null) {
                $sessionId = $ctx->insert('academic_sessions', [
                    'name' => $name,
                    'start_date' => "$start-09-01 00:00:00",
                    'end_date' => ($start + 1) . '-08-31 23:59:59',
                    'is_active' => false,
                ]);
                $ctx->mapPut('session', $name, 'academic_session', 'academic_sessions', $sessionId);
                $ctx->count('academic_session', 'created');
                $lookups->forget("session:$name");
            } else {
                $ctx->skip('academic_session', 'This session already exists.');
            }

            foreach ([1, 2] as $n) {
                if ($lookups->semesterId($sessionId, $n) !== null) {
                    $ctx->skip('semester', 'This semester already exists in its session.');
                    continue;
                }
                [$from, $to] = $n === 1
                    ? ["$start-09-01 00:00:00", ($start + 1) . '-02-28 23:59:59']
                    : [($start + 1) . '-03-01 00:00:00', ($start + 1) . '-08-31 23:59:59'];
                $semesterId = $ctx->insert('semesters', [
                    'academic_session_id' => $sessionId,
                    'name' => LegacyValues::semesterName($n),
                    'start_date' => $from,
                    'end_date' => $to,
                    'is_active' => false,
                ]);
                $ctx->mapPut('semester', "$sessionId:$n", 'semester', 'semesters', $semesterId);
                $ctx->count('semester', 'created');
                $lookups->forget("semester:$sessionId:$n");
            }
        }

        if ($current !== null) {
            $active = DB::table('academic_sessions')->where('is_active', true)->pluck('name')->all();
            if (! in_array($current, $active, true)) {
                $ctx->warning('CURRENT_SESSION_NOT_ACTIVE', 'academic_session', null, $current, "The old portal's current session is $current (" . $ctx->currentSessionInfo()[1] . '), but it is not the active session in this app (active here: ' . ($active === [] ? 'none' : implode(', ', $active)) . "). The import never changes the active session: set $current active in Academic Calendar before go-live.");
            }
        }
    }

    // --------------------------------------------------------------- programs

    private function programs(RunContext $ctx, Lookups $lookups, ?int $majorProgramId): void
    {
        $types = config('legacy_migration.program_types');
        $combos = [];   // "deptKey:TYPE" => [deptLegacyId|null, type, moodleCategoryIds[]]

        $collect = function ($rows) use (&$combos) {
            foreach ($rows as $r) {
                $dept = ($r->department_id === null || (int) $r->department_id === 0) ? 'default' : (string) (int) $r->department_id;
                $type = LegacyValues::programType($r->program);
                $key = "$dept:$type";
                $combos[$key] ??= [$dept, $type, []];
                if (! empty($r->program_id) && ctype_digit((string) $r->program_id)) {
                    $combos[$key][2][(int) $r->program_id] = true;
                }
            }
        };
        $collect($ctx->legacy->table('application_payments')->whereNull('deleted_at')->distinct()->get(['department_id', 'program', 'program_id']));
        $collect($ctx->legacy->table('users')->whereNull('deleted_at')->where('role', 'STUDENT')->distinct()->get(['department_id', 'program', 'program_id']));

        $validDepts = $ctx->legacy->table('departments')->pluck('id')->map(fn ($v) => (string) $v)->all();
        $ctx->setTotal(count($combos), 'Programmes');
        $ctx->line('Programmes: ' . count($combos) . ' department/programme-type combinations.');

        foreach ($combos as $key => [$dept, $type, $categories]) {
            $legacyDept = in_array($dept, $validDepts, true) ? $dept : 'default';
            $key = "$legacyDept:$type";
            $ctx->atomic('program', 'program_key', $key, function () use ($ctx, $lookups, $key, $legacyDept, $type, $types, $majorProgramId, $categories) {
                $programId = $ctx->mapGet('program_key', $key, 'program');
                if ($programId === null) {
                    $departmentId = $legacyDept === 'default' ? $lookups->defaultDepartmentId() : $lookups->departmentId($legacyDept);
                    if ($departmentId === null) {
                        $ctx->error('DEPARTMENT_NOT_MIGRATED', 'program', 'departments', $legacyDept, "Department #$legacyDept was not migrated, so its $type programme cannot be created.");

                        return;
                    }
                    $dept = $departmentId > 0 ? DB::table('departments')->where('id', $departmentId)->first(['name', 'code']) : null;
                    $deptName = $dept->name ?? 'Department ' . $legacyDept;
                    $deptCode = $dept->code ?? LegacyValues::codeFrom($deptName, 8);
                    $spec = $types[$type];
                    $name = $spec['degree_type'] . ' ' . $deptName;

                    $existing = DB::table('programs')->where('department_id', $departmentId)
                        ->where(fn ($q) => $q->whereRaw('LOWER(name) = ?', [Str::lower($name)])->orWhere('degree_type', $spec['degree_type']))
                        ->value('id');
                    if ($existing !== null) {
                        $programId = (int) $existing;
                        // A reused programme with no major programme would hide its
                        // students from every major-programme-scoped admin.
                        if ($majorProgramId !== null && DB::table('programs')->where('id', $programId)->whereNull('major_program_id')->exists()) {
                            $ctx->update('programs', $programId, ['major_program_id' => $majorProgramId]);
                        }
                        $ctx->skip('program', 'The department already has a programme with this name or degree type; reused it.');
                        $ctx->line("  reuse programme #$programId for $name");
                    } else {
                        $programId = $ctx->insert('programs', [
                            'department_id' => $departmentId,
                            'major_program_id' => $majorProgramId,
                            'name' => mb_substr($name, 0, 200),
                            'code' => $this->uniqueCode('programs', $deptCode . '-' . $type, 20),
                            'degree_type' => $spec['degree_type'],
                            'program_category' => $spec['category'],
                            'duration_years' => $spec['duration_years'],
                            'min_credit_units' => $spec['min_credit_units'],
                            'is_active' => true,
                        ]);
                        $ctx->count('program', 'created');
                    }
                    $ctx->mapPut('program_key', $key, 'program', 'programs', $programId);
                } else {
                    $ctx->skip('program', 'Already migrated in an earlier run.');
                }

                // Old program_id = a Moodle category id. Remember which
                // programme it belongs to for the moodle_links step.
                foreach (array_keys($categories) as $categoryId) {
                    if ($ctx->mapGet('moodle_category', $categoryId, 'program') === null) {
                        $ctx->mapPut('moodle_category', $categoryId, 'program', 'programs', $programId);
                    }
                }
            });
            $ctx->tick();
        }
    }
}
