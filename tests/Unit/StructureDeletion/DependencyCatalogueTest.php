<?php

namespace Tests\Unit\StructureDeletion;

use App\Modules\InstanceReset\ReferenceGraph;
use App\Modules\StructureDeletion\DependencyCatalogue;
use App\Modules\StructureDeletion\Support\DependencyGroup;
use App\Modules\StructureDeletion\Support\Subject;
use App\Modules\StructureDeletion\SubjectResolver;
use PHPUnit\Framework\TestCase;

/**
 * Pure logic, no DB — smart delete's safety net: every reference the
 * ReferenceGraph knows about that points at a subject table has a rule, and
 * the contract's fixed rules (required vs optional, never-removed history)
 * hold for every type.
 */
class DependencyCatalogueTest extends TestCase
{
    /** History that must never be in `removed` (API_CONTRACT.md "Never removed"). */
    private const NEVER_REMOVED = [
        'students', 'admissions', 'admission_applications', 'admission_program_choices', 'cohorts',
        'student_enrollments', 'grades', 'student_session_standings', 'promotion_runs', 'promotion_run_items',
        'invoices', 'payments', 'fee_types', 'audit_logs', 'admission_stage_progress',
    ];

    /**
     * Deliberate exceptions, "type:key": a major programme's admission steps
     * are always deleted with it (product decision, 2026-12-03), and
     * applicants' progress on them goes too.
     */
    private const HISTORY_REMOVAL_ALLOWED = ['major_program:admission_stage_progress.step_id'];

    private function subject(string $type, array $facts = []): Subject
    {
        return new Subject($type, 1, SubjectResolver::TYPES[$type]['table'], 'X', null, [], [10], null, $facts + ['parentId' => 5]);
    }

    public function test_every_graph_edge_pointing_at_a_subject_table_is_covered(): void
    {
        foreach (array_keys(SubjectResolver::TYPES) as $type) {
            foreach ([false, true] as $stepsHaveProgress) {
                $s = $this->subject($type, ['stepsHaveProgress' => $stepsHaveProgress]);
                $covered = DependencyCatalogue::coveredKeys($s);
                foreach (ReferenceGraph::edges() as [$child, $col, $parent]) {
                    if ($parent === $s->table) {
                        $this->assertContains("$child.$col", $covered, "$type: $child.$col references {$s->table} but has no smart-delete rule");
                    }
                }
            }
        }
    }

    public function test_keys_are_unique_per_type_and_history_is_never_removed(): void
    {
        foreach (array_keys(SubjectResolver::TYPES) as $type) {
            foreach ([false, true] as $stepsHaveProgress) {
                $groups = DependencyCatalogue::for($this->subject($type, ['stepsHaveProgress' => $stepsHaveProgress]));
                $keys = array_map(fn (DependencyGroup $g) => $g->key, $groups);
                $this->assertSame(count($keys), count(array_unique($keys)), "$type: duplicate group key");

                foreach ($groups as $g) {
                    if ($g->bucket === DependencyGroup::REMOVED && ! in_array("$type:{$g->key}", self::HISTORY_REMOVAL_ALLOWED, true)) {
                        $this->assertNotContains($g->table, self::NEVER_REMOVED, "$type: {$g->key} would delete history");
                    }
                    if ($g->bucket === DependencyGroup::REASSIGN) {
                        $this->assertTrue(SubjectResolver::isKnownType((string) $g->targetType), "$type: {$g->key} has no valid target type");
                    }
                }
            }
        }
    }

    public function test_contract_rules_for_required_and_optional_groups(): void
    {
        $required = [
            'major_program' => ['user_roles.major_program_id', 'fee_types.major_program_id', 'settlement_accounts.major_program_id', 'academic_sessions.major_program_id', 'grading_schemes.major_program_id', 'admission_program_choices.major_program_id', 'grade_pull_jobs.major_program_id', 'gateway_assignment_history.major_program_id', 'promotion_runs.major_program_id'],
            'program' => ['students.program_id', 'admissions.program_id', 'admission_applications.program_id', 'cohorts.program_id', 'fee_types.program_id', 'admission_program_choices.program_id'],
            'level' => ['students.current_level_id', 'courses.level_id', 'fee_types.level_id'],
            'academic_unit_type' => ['academic_units.type_id'],
        ];
        $optional = [
            'major_program' => ['faculties.major_program_id', 'departments.major_program_id', 'programs.major_program_id'],
            'faculty' => ['departments.faculty_id'],
            'department' => ['programs.department_id', 'lecturers.department_id', 'staff.department_id', 'courses.owning_department_id'],
            'level' => ['programs.entry_level_id'],
            'cohort' => ['students.current_cohort_id', 'admissions.cohort_id', 'admission_applications.cohort_id'],
            'academic_unit' => ['academic_units.parent_id', 'departments.parent_academic_unit_id', 'programs.parent_academic_unit_id'],
        ];

        foreach (['required' => $required, 'optional' => $optional] as $kind => $map) {
            foreach ($map as $type => $keys) {
                $byKey = [];
                foreach (DependencyCatalogue::for($this->subject($type)) as $g) {
                    $byKey[$g->key] = $g;
                }
                foreach ($keys as $key) {
                    $this->assertArrayHasKey($key, $byKey, "$type: missing $key");
                    $this->assertSame(DependencyGroup::REASSIGN, $byKey[$key]->bucket, "$type: $key must be a reassign group");
                    $this->assertSame($kind === 'required', $byKey[$key]->required, "$type: $key must be $kind");
                }
            }
        }
    }

    public function test_programme_steps_are_removed_unless_admission_progress_depends_on_them(): void
    {
        $find = function (bool $progress): DependencyGroup {
            foreach (DependencyCatalogue::for($this->subject('program', ['stepsHaveProgress' => $progress])) as $g) {
                if ($g->key === 'admission_step_definitions.program_id') {
                    return $g;
                }
            }
            $this->fail('no admission_step_definitions.program_id group');
        };

        $this->assertSame(DependencyGroup::REMOVED, $find(false)->bucket);
        $this->assertSame(DependencyGroup::REASSIGN, $find(true)->bucket);
        $this->assertTrue($find(true)->required);
    }

    public function test_major_programme_steps_are_always_removed_never_reassigned(): void
    {
        $buckets = [];
        foreach (DependencyCatalogue::for($this->subject('major_program')) as $g) {
            $buckets[$g->key] = $g->bucket;
        }

        foreach (['admission_step_definitions.major_program_id', 'admission_form_fields.admission_step_definition_id', 'admission_stage_progress.step_id'] as $key) {
            $this->assertSame(DependencyGroup::REMOVED, $buckets[$key] ?? null, "major_program: $key must be removed");
        }
    }

    public function test_child_units_of_a_standalone_unit_default_to_its_parent(): void
    {
        foreach (DependencyCatalogue::for($this->subject('academic_unit')) as $g) {
            if ($g->key === 'academic_units.parent_id') {
                $this->assertSame(5, $g->fallbackValue);
                $this->assertFalse($g->required);

                return;
            }
        }
        $this->fail('no academic_units.parent_id group');
    }
}
