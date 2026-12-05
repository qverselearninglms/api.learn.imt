<?php

namespace App\Modules\StructureDeletion;

use App\Modules\StructureDeletion\Support\DependencyGroup as G;
use App\Modules\StructureDeletion\Support\Subject;
use Illuminate\Support\Facades\DB;

/**
 * Smart delete — every dependent of each subject type and what happens to
 * it (API_CONTRACT.md "Dependency rules"). The edges themselves come from
 * App\Modules\InstanceReset\ReferenceGraph; a test asserts every graph
 * edge pointing at a subject table is covered here, and ImpactService
 * refuses to delete while an uncovered reference (graph or live DB FK)
 * still has rows, so a new FK can never be silently cascaded or orphaned.
 *
 * Groups are built for every type regardless of row counts (ImpactService
 * drops the empty ones), so the set of covered keys never depends on data.
 */
final class DependencyCatalogue
{
    /** @return list<G> */
    public static function for(Subject $s): array
    {
        $groups = match ($s->type) {
            'major_program' => self::majorProgram($s),
            'faculty' => self::faculty($s),
            'department' => self::department($s),
            'program' => self::program($s),
            'level' => self::level($s),
            'cohort' => self::cohort($s),
            'academic_unit' => self::academicUnit($s),
            'academic_unit_type' => self::academicUnitType($s),
        };

        return array_merge($groups, self::legacy($s));
    }

    /** @return list<string> "table.column" keys this type handles (coverage check). */
    public static function coveredKeys(Subject $s): array
    {
        return array_values(array_unique(array_map(fn (G $g) => $g->key, self::for($s))));
    }

    // ---- per type -------------------------------------------------------

    private static function majorProgram(Subject $s): array
    {
        $id = $s->id;
        $req = fn (string $table, string $label, string $detail) => self::reassign($table, 'major_program_id', $id, $label, $detail, true, 'major_program');
        $opt = fn (string $table, string $label, string $detail) => self::reassign($table, 'major_program_id', $id, $label, $detail, false, 'major_program');
        $own = fn (string $table, string $label, string $detail) => self::removeWhere($table, 'major_program_id', $id, $label, $detail);

        return [
            $req('user_roles', 'Scoped role assignments', 'Roles limited to this major programme. Clearing the scope would widen them to every major programme.'),
            $req('academic_sessions', 'Academic sessions', 'Sessions belong to a major programme; clearing it would make them institution-wide.'),
            $req('fee_types', 'Fee types', 'Clearing the major programme would bill these fees to every major programme.'),
            $req('settlement_accounts', 'Settlement accounts', 'Clearing the major programme would make these accounts institution-wide.'),
            $req('grading_schemes', 'Grading schemes', 'Clearing the major programme would make these schemes institution-wide.'),
            $req('admission_program_choices', "Applicants' programme choices", 'Admission history; never deleted.'),
            $req('grade_pull_jobs', 'Grade pull jobs', 'Result history; clearing the major programme would widen the job to every major programme.'),
            $req('gateway_assignment_history', 'Payment gateway history', 'Payment history; clearing it would read as the institution default.'),
            $req('promotion_runs', 'Promotion runs', 'Promotion history; the runs and their items are kept and move to the chosen major programme.'),
            $opt('faculties', 'Faculties', 'Left without a major programme unless you pick one.'),
            $opt('departments', 'Departments', 'Left without a major programme unless you pick one.'),
            $opt('programs', 'Programmes', 'Left without a major programme unless you pick one.'),
            ...self::mirror($s, 'major_program_id'),
            $own('result_policies', 'Result policy', "The major programme's own result configuration."),
            $own('promotion_policies', 'Promotion policy', "The major programme's own promotion configuration."),
            $own('admission_sequence_rule_settings', 'Admission sequence rules', "The major programme's own admission rule settings."),
            $own('major_program_gateway_assignments', 'Payment gateway assignment', "The major programme's own gateway choice. Payments are kept."),
            new G(G::REMOVED, 'split_rule_entries.split_rule_id', 'Split rule entries', 'Entries of the split rules below.', 'split_rule_entries', 'split_rule_id',
                fn () => DB::table('split_rule_entries')->whereIn('split_rule_id', DB::table('split_rules')->where('major_program_id', $id)->select('id'))),
            $own('split_rules', 'Split rules', "The major programme's own payment split configuration. Payments are kept."),
            // The major programme's admission steps go with it — never moved.
            // Their form fields and applicants' progress on them would cascade
            // anyway; listed here so the impact shows them. Applications kept.
            ...self::stepChildren(fn () => DB::table('admission_step_definitions')->where('major_program_id', $id)->select('id')),
            $own('admission_step_definitions', 'Admission steps', "The major programme's own admission steps. Applications are kept."),
        ];
    }

    /**
     * What deleting a set of admission steps takes with it (both cascade).
     *
     * @param  \Closure(): \Illuminate\Database\Query\Builder  $stepIds
     * @return list<G>
     */
    private static function stepChildren(\Closure $stepIds): array
    {
        return [
            new G(G::REMOVED, 'admission_form_fields.admission_step_definition_id', 'Admission form fields', 'Form fields of the admission steps below.', 'admission_form_fields', 'admission_step_definition_id',
                fn () => DB::table('admission_form_fields')->whereIn('admission_step_definition_id', $stepIds())),
            new G(G::REMOVED, 'admission_stage_progress.step_id', "Applicants' progress on these steps", "Applicants' saved progress (acknowledgements, uploaded-document links) on the admission steps below. Their applications and documents are kept.", 'admission_stage_progress', 'step_id',
                fn () => DB::table('admission_stage_progress')->whereIn('step_id', $stepIds())),
        ];
    }

    private static function faculty(Subject $s): array
    {
        $id = $s->id;

        return [
            self::reassign('departments', 'faculty_id', $id, 'Departments', 'Departments are kept: moved to the faculty you pick, or left without a faculty.', false, 'faculty'),
            ...self::mirror($s, 'faculty_id'),
            self::noop('faculties', 'dean_user_id', $id, 'Dean assignment', "The dean's account is kept; only the assignment goes with the faculty."),
        ];
    }

    private static function department(Subject $s): array
    {
        $id = $s->id;

        return [
            self::reassign('programs', 'department_id', $id, 'Programmes', 'Programmes are kept: moved to the department you pick, or left without a department.', false, 'department'),
            self::reassign('lecturers', 'department_id', $id, 'Lecturers', 'Lecturers are kept: moved to the department you pick, or left without a department.', false, 'department'),
            self::reassign('staff', 'department_id', $id, 'Staff', 'Staff are kept: moved to the department you pick, or left without a department.', false, 'department'),
            self::reassign('courses', 'owning_department_id', $id, 'Owned courses', 'Courses are kept: moved to the department you pick, or left without an owning department.', false, 'department'),
            ...self::mirror($s, 'department_id'),
            self::noop('departments', 'hod_user_id', $id, 'HOD assignment', "The HOD's account is kept; only the assignment goes with the department."),
        ];
    }

    private static function program(Subject $s): array
    {
        $id = $s->id;
        $req = fn (string $table, string $column, string $label, string $detail) => self::reassign($table, $column, $id, $label, $detail, true, 'program');
        $groups = [
            $req('students', 'program_id', 'Students', 'Students must belong to a programme. They are kept, with all their records.'),
            $req('admissions', 'program_id', 'Admissions', 'Admission history; never deleted.'),
            $req('admission_applications', 'program_id', 'Applications (first choice)', 'Admission history; never deleted.'),
            $req('admission_applications', 'second_choice_program_id', 'Applications (second choice)', 'Admission history; never deleted.'),
            $req('admission_program_choices', 'program_id', "Applicants' programme choices", 'Admission history; never deleted.'),
            $req('cohorts', 'program_id', 'Cohorts', 'Cohorts are kept and move with their students. A cohort code already used in the target programme blocks the move.'),
            $req('fee_types', 'program_id', 'Fee types', 'Clearing the programme would bill these fees to every programme.'),
            $req('student_session_standings', 'program_id', 'Session standings', 'Academic history; never deleted.'),
            $req('promotion_run_items', 'program_id', 'Promotion run items', 'Promotion history; never deleted.'),
        ];

        // Programme-specific admission steps are configuration — unless an
        // applicant's stage progress already points at one (deleting the
        // step would cascade that admission history away), in which case
        // they move to the chosen programme instead.
        $groups[] = $s->fact('stepsHaveProgress', false)
            ? $req('admission_step_definitions', 'program_id', 'Programme-specific admission steps', "Applicants' progress references these steps, so they are kept and move to the chosen programme.")
            : self::removeWhere('admission_step_definitions', 'program_id', $id, 'Programme-specific admission steps', "This programme's own admission steps (and their form fields). Applications are kept.");

        return array_merge($groups, [
            self::removeWhere('program_courses', 'program_id', $id, 'Course mappings', "The programme's curriculum list. Courses themselves are kept."),
            self::removeWhere('admission_cycle_requirements', 'program_id', $id, 'Admission cycle requirements', "This programme's entry requirements per cycle (clearing the programme would apply them to every programme)."),
            new G(G::REMOVED, 'moodle_sync_cohort_members.moodle_sync_cohort_id', 'LMS cohort memberships (local)', 'Local membership records of the LMS cohort links below.', 'moodle_sync_cohort_members', 'moodle_sync_cohort_id',
                fn () => DB::table('moodle_sync_cohort_members')->whereIn('moodle_sync_cohort_id', DB::table('moodle_sync_cohorts')->where('program_id', $id)->select('id'))),
            self::removeWhere('moodle_sync_cohorts', 'program_id', $id, 'LMS cohort links', 'Local links only; the cohorts stay on the LMS.'),
            ...self::mirror($s, 'program_id'),
        ]);
    }

    private static function level(Subject $s): array
    {
        $id = $s->id;
        $req = fn (string $table, string $column, string $label, string $detail) => self::reassign($table, $column, $id, $label, $detail, true, 'level');

        return [
            $req('students', 'current_level_id', 'Students (current level)', 'Students are kept and move to the level you pick.'),
            $req('courses', 'level_id', 'Courses', 'Courses must have a level. They are kept.'),
            $req('admissions', 'level_id', 'Admissions', 'Admission history; never deleted.'),
            $req('fee_types', 'level_id', 'Fee types', 'Clearing the level would bill these fees to every level.'),
            $req('student_session_standings', 'level_id', 'Session standings', 'Academic history; never deleted.'),
            $req('student_session_standings', 'next_level_id', 'Session standings (next level)', 'Academic history; never deleted.'),
            $req('promotion_run_items', 'current_level_id', 'Promotion run items (current level)', 'Promotion history; never deleted.'),
            $req('promotion_run_items', 'proposed_next_level_id', 'Promotion run items (proposed level)', 'Promotion history; never deleted.'),
            $req('promotion_run_items', 'final_next_level_id', 'Promotion run items (final level)', 'Promotion history; never deleted.'),
            self::reassign('programs', 'entry_level_id', $id, 'Programme entry level', 'Left without an entry level unless you pick one.', false, 'level'),
            new G(G::REMOVED, 'moodle_sync_cohort_members.moodle_sync_cohort_id', 'LMS cohort memberships (local)', 'Local membership records of the LMS cohort links below.', 'moodle_sync_cohort_members', 'moodle_sync_cohort_id',
                fn () => DB::table('moodle_sync_cohort_members')->whereIn('moodle_sync_cohort_id', DB::table('moodle_sync_cohorts')->where('level_id', $id)->select('id'))),
            self::removeWhere('moodle_sync_cohorts', 'level_id', $id, 'LMS cohort links', 'Local links only; the cohorts stay on the LMS.'),
            ...self::mirror($s, 'level_id'),
        ];
    }

    private static function cohort(Subject $s): array
    {
        $id = $s->id;

        return [
            self::reassign('students', 'current_cohort_id', $id, 'Students', 'Students are kept: moved to the cohort you pick (same programme), or left without a cohort.', false, 'cohort'),
            self::reassign('admissions', 'cohort_id', $id, 'Admissions', 'Admissions are kept: moved to the cohort you pick (same programme), or left without a cohort.', false, 'cohort'),
            self::reassign('admission_applications', 'cohort_id', $id, 'Applications', 'Applications are kept: moved to the cohort you pick (same programme), or left without a cohort.', false, 'cohort'),
        ];
    }

    private static function academicUnit(Subject $s): array
    {
        $id = $s->id;
        $parentId = $s->fact('parentId');

        return [
            new G(G::REASSIGN, 'academic_units.parent_id', 'Child structure nodes', 'Kept: moved under the node you pick, or by default under this node\'s parent' . ($parentId === null ? ' (top level).' : '.'),
                'academic_units', 'parent_id', fn () => DB::table('academic_units')->where('parent_id', $id),
                required: false, targetType: 'academic_unit', fallbackValue: $parentId, fallbackLabel: $parentId === null ? 'top level' : 'parent node'),
            self::reassign('departments', 'parent_academic_unit_id', $id, 'Department placements', 'Departments are kept: placed under the node you pick, or left unplaced.', false, 'academic_unit'),
            self::reassign('programs', 'parent_academic_unit_id', $id, 'Programme placements', 'Programmes are kept: placed under the node you pick, or left unplaced.', false, 'academic_unit'),
            self::removeWhere('moodle_sync_categories', 'academic_unit_id', $id, 'LMS category link', 'Local link only; the category stays on the LMS.'),
        ];
    }

    private static function academicUnitType(Subject $s): array
    {
        return [
            self::reassign('academic_units', 'type_id', $s->id, 'Structure nodes', 'Every structure node needs a type. The nodes are kept.', true, 'academic_unit_type'),
        ];
    }

    // ---- shared ----------------------------------------------------------

    /**
     * The subject's own academic_units mirror node(s), their LMS category
     * links, and placements pointing at them. Child nodes of a mirror node
     * are never removed: the executor re-parents them first.
     *
     * @return list<G>
     */
    private static function mirror(Subject $s, string $column): array
    {
        $ids = $s->mirrorIds;
        $in = fn (string $table, string $col) => fn () => DB::table($table)->whereIn($col, $ids === [] ? [0] : $ids);

        return [
            new G(G::REMOVED, 'moodle_sync_categories.academic_unit_id', 'LMS category links', 'Local links only; the categories stay on the LMS.', 'moodle_sync_categories', 'academic_unit_id', $in('moodle_sync_categories', 'academic_unit_id')),
            new G(G::REMOVED, "academic_units.$column", 'Structure node', 'The record\'s own node in the structure tree. Nodes under it move up to its parent first.', 'academic_units', $column,
                fn () => DB::table('academic_units')->where($column, $s->id)),
            new G(G::UNLINKED, 'departments.parent_academic_unit_id', 'Department placements', 'Departments placed directly under the removed node become unplaced.', 'departments', 'parent_academic_unit_id', $in('departments', 'parent_academic_unit_id')),
            new G(G::UNLINKED, 'programs.parent_academic_unit_id', 'Programme placements', 'Programmes placed directly under the removed node become unplaced.', 'programs', 'parent_academic_unit_id', $in('programs', 'parent_academic_unit_id')),
        ];
    }

    /** legacy_id_map / legacy_run_records rows mapping to the subject (no FK). @return list<G> */
    private static function legacy(Subject $s): array
    {
        return array_map(fn (string $table) => new G(G::REMOVED, "$table.new_id", $table === 'legacy_id_map' ? 'Legacy id-map rows' : 'Legacy migration run records',
            'Migration bookkeeping pointing at this record.', $table, 'new_id',
            fn () => DB::table($table)->where('new_table', $s->table)->where('new_id', $s->id)), ['legacy_id_map', 'legacy_run_records']);
    }

    private static function reassign(string $table, string $column, int $id, string $label, string $detail, bool $required, string $targetType): G
    {
        return new G(G::REASSIGN, "$table.$column", $label, $detail, $table, $column, fn () => DB::table($table)->where($column, $id), $required, $targetType);
    }

    private static function removeWhere(string $table, string $column, int $id, string $label, string $detail): G
    {
        return new G(G::REMOVED, "$table.$column", $label, $detail, $table, $column, fn () => DB::table($table)->where($column, $id));
    }

    /** A value stored on the subject row itself (dean/HOD) — reported, nothing to do. */
    private static function noop(string $table, string $column, int $id, string $label, string $detail): G
    {
        return new G(G::REMOVED, "$table.$column", $label, $detail, $table, $column, fn () => DB::table($table)->where('id', $id)->whereNotNull($column), noop: true);
    }
}
