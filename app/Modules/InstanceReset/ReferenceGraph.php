<?php

namespace App\Modules\InstanceReset;

/**
 * Instance reset (proposal, 2026-10-05) — the real foreign-key graph of
 * this codebase, extracted directly from every live migration (not
 * hand-transcribed from TABLE_AUDIT.md, which was written against a
 * sibling deployment and predates several tables this codebase already
 * has). Used for: (1) a safe deletion order (topological sort, so a
 * RESTRICT foreign key is never violated), (2) NULL fix-ups (a `setNull`
 * reference whose parent is being cleared but whose child survives,
 * because the child's group isn't in the resolved closure), (3) actor
 * fix-ups (a `*_by`/`*_user_id`-style reference to `users` on a surviving
 * row that points at a deleted account).
 *
 * `onDelete` here is the real DB rule, used only for its RESTRICT-vs-not
 * signal (none of this matters for deciding WHAT gets deleted — that's
 * ResetCatalogue::GROUP_CASCADES_TO, the business-level cascade — only for
 * safe ORDERING and for telling a genuine "child row survives, NULL it"
 * case apart from "child row is already being deleted for its own
 * reasons").
 */
final class ReferenceGraph
{
    /** @return list<array{0: string, 1: string, 2: string, 3: string}> [child, column, parent, onDelete] */
    public static function edges(): array
    {
        return array_merge(self::dbForeignKeys(), self::logicalReferences());
    }

    /**
     * @return list<string> a safe delete order for the given tables (children
     * before parents), computed from the real FK graph restricted to this
     * set. Tables with no edges among themselves keep a stable relative
     * order (their catalogue declaration order).
     */
    public static function deletionOrder(array $tables): array
    {
        $tableSet = array_fill_keys($tables, true);
        $edges = array_filter(self::edges(), fn ($e) => isset($tableSet[$e[0]]) && isset($tableSet[$e[2]]) && $e[0] !== $e[2]);

        return self::topoSortChildrenFirst($tables, $edges);
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string}> $edges */
    private static function topoSortChildrenFirst(array $tables, array $edges): array
    {
        // "child must precede parent" => in topo-sort terms, draw the edge
        // parent -> child (parent depends on child being gone first), then
        // a standard Kahn's algorithm on that graph yields children-first.
        $dependsOn = array_fill_keys($tables, []); // parent => [child, child, ...] still to place
        $blocks = array_fill_keys($tables, []);    // child => [parent, parent, ...] waiting on this child

        foreach ($edges as [$child, , $parent]) {
            if ($child === $parent) {
                continue;
            } // self-reference: handled at delete time (NULL self-FK col, then batch-delete), not an ordering edge
            $dependsOn[$parent][] = $child;
            $blocks[$child][] = $parent;
        }

        $remaining = [];
        foreach ($tables as $t) {
            $remaining[$t] = count(array_unique($dependsOn[$t]));
        }

        $ready = array_values(array_filter($tables, fn ($t) => $remaining[$t] === 0));
        $done = [];
        $result = [];

        while ($ready !== []) {
            $t = array_shift($ready);
            if (isset($done[$t])) {
                continue;
            }
            $done[$t] = true;
            $result[] = $t;
            foreach (array_unique($blocks[$t] ?? []) as $blockedParent) {
                if (isset($done[$blockedParent])) {
                    continue;
                }
                $remaining[$blockedParent]--;
                if ($remaining[$blockedParent] <= 0) {
                    $ready[] = $blockedParent;
                }
            }
        }

        // Anything left over means a real cycle among non-self-references
        // (shouldn't happen on this graph) - append in catalogue order
        // rather than silently drop a table from the plan.
        foreach ($tables as $t) {
            if (! isset($done[$t])) {
                $result[] = $t;
            }
        }

        return $result;
    }

    /** setNull references whose parent table is $parent. @return list<array{0: string, 1: string}> [table, column] */
    public static function nullFixupsFor(string $parentTable): array
    {
        $out = [];
        foreach (self::edges() as [$child, $col, $parent, $onDelete]) {
            if ($parent === $parentTable && $onDelete === 'setNull') {
                $out[] = [$child, $col];
            }
        }

        return $out;
    }

    /** Every reference pointing at `users`, for actor fix-ups on survivor rows. @return list<array{0: string, 1: string, 2: string}> [table, column, onDelete] */
    public static function userReferences(): array
    {
        $out = [];
        foreach (self::edges() as [$child, $col, $parent, $onDelete]) {
            if ($parent === 'users' && $col !== 'user_id') { // user_id is ownership, not "who did it" - handled by group cascade, not an actor fix-up
                $out[] = [$child, $col, $onDelete];
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string}> */
    private static function dbForeignKeys(): array
    {
        return [
        ['users', 'imported_by', 'users', 'setNull'],
        ['password_resets', 'user_id', 'users', 'cascade'],
        ['feature_flags', 'updated_by', 'users', 'restrict'],
        ['user_roles', 'user_id', 'users', 'cascade'],
        ['user_roles', 'role_id', 'roles', 'cascade'],
        ['user_roles', 'major_program_id', 'major_programs', 'setNull'],
        ['role_permissions', 'role_id', 'roles', 'cascade'],
        ['role_permissions', 'permission_id', 'permissions', 'cascade'],
        ['refresh_tokens', 'user_id', 'users', 'cascade'],
        ['faculties', 'major_program_id', 'major_programs', 'setNull'],
        ['departments', 'faculty_id', 'faculties', 'cascade'],
        ['departments', 'major_program_id', 'major_programs', 'setNull'],
        ['departments', 'parent_academic_unit_id', 'academic_units', 'setNull'],
        ['academic_sessions', 'major_program_id', 'major_programs', 'setNull'],
        ['academic_sessions', 'locked_by', 'users', 'setNull'],
        ['semesters', 'academic_session_id', 'academic_sessions', 'cascade'],
        ['semesters', 'locked_by', 'users', 'setNull'],
        ['programs', 'department_id', 'departments', 'cascade'],
        ['programs', 'parent_academic_unit_id', 'academic_units', 'setNull'],
        ['programs', 'grading_scheme_id', 'grading_schemes', 'setNull'],
        ['programs', 'major_program_id', 'major_programs', 'setNull'],
        ['programs', 'entry_level_id', 'levels', 'setNull'],
        ['lecturers', 'user_id', 'users', 'cascade'],
        ['lecturers', 'department_id', 'departments', 'restrict'],
        ['staff', 'user_id', 'users', 'cascade'],
        ['staff', 'department_id', 'departments', 'setNull'],
        ['courses', 'level_id', 'levels', 'restrict'],
        ['courses', 'owning_department_id', 'departments', 'restrict'],
        ['program_courses', 'program_id', 'programs', 'cascade'],
        ['program_courses', 'course_id', 'courses', 'cascade'],
        ['course_offerings', 'course_id', 'courses', 'cascade'],
        ['course_offerings', 'academic_session_id', 'academic_sessions', 'restrict'],
        ['course_offerings', 'semester_id', 'semesters', 'restrict'],
        ['course_offering_lecturers', 'offering_id', 'course_offerings', 'cascade'],
        ['course_offering_lecturers', 'lecturer_id', 'lecturers', 'cascade'],
        ['course_lecturers', 'course_id', 'courses', 'cascade'],
        ['course_lecturers', 'lecturer_id', 'lecturers', 'cascade'],
        ['course_prerequisites', 'course_id', 'courses', 'cascade'],
        ['course_prerequisites', 'prerequisite_id', 'courses', 'cascade'],
        ['class_schedules', 'offering_id', 'course_offerings', 'cascade'],
        ['class_schedules', 'lecturer_id', 'lecturers', 'cascade'],
        ['attendance', 'schedule_id', 'class_schedules', 'cascade'],
        ['grade_scales', 'grading_scheme_id', 'grading_schemes', 'cascade'],
        ['admission_applications', 'user_id', 'users', 'cascade'],
        ['admission_applications', 'session_id', 'academic_sessions', 'restrict'],
        ['admission_applications', 'second_choice_program_id', 'programs', 'restrict'],
        ['application_documents', 'application_id', 'admission_applications', 'cascade'],
        ['admissions', 'application_id', 'admission_applications', 'cascade'],
        ['admissions', 'program_id', 'programs', 'restrict'],
        ['admissions', 'level_id', 'levels', 'restrict'],
        ['admissions', 'session_id', 'academic_sessions', 'restrict'],
        ['admissions', 'cohort_id', 'cohorts', 'setNull'],
        ['admission_applications', 'cohort_id', 'cohorts', 'setNull'],
        ['students', 'user_id', 'users', 'cascade'],
        ['students', 'admission_id', 'admissions', 'setNull'],
        ['students', 'program_id', 'programs', 'restrict'],
        ['students', 'current_level_id', 'levels', 'restrict'],
        ['students', 'current_cohort_id', 'cohorts', 'setNull'],
        ['student_enrollments', 'student_id', 'students', 'cascade'],
        ['student_enrollments', 'offering_id', 'course_offerings', 'cascade'],
        ['student_enrollments', 'semester_id', 'semesters', 'restrict'],
        ['grades', 'student_id', 'students', 'cascade'],
        ['grades', 'semester_id', 'semesters', 'restrict'],
        ['grades', 'grade_scale_id', 'grade_scales', 'restrict'],
        ['grades', 'grading_scheme_id', 'grading_schemes', 'setNull'],
        ['grades', 'submitted_by', 'users', 'setNull'],
        ['grades', 'published_by', 'users', 'setNull'],
        ['cgpa_history', 'student_id', 'students', 'cascade'],
        ['cgpa_history', 'semester_id', 'semesters', 'restrict'],
        ['fee_types', 'session_id', 'academic_sessions', 'restrict'],
        ['fee_types', 'program_id', 'programs', 'restrict'],
        ['fee_types', 'level_id', 'levels', 'restrict'],
        ['fee_types', 'major_program_id', 'major_programs', 'setNull'],
        ['invoices', 'user_id', 'users', 'cascade'],
        ['invoices', 'student_id', 'students', 'cascade'],
        ['invoices', 'fee_type_id', 'fee_types', 'restrict'],
        ['invoices', 'session_id', 'academic_sessions', 'restrict'],
        ['invoices', 'waived_by', 'users', 'setNull'],
        ['payments', 'invoice_id', 'invoices', 'cascade'],
        ['payments', 'gateway_id', 'payment_gateways', 'setNull'],
        ['payment_transactions', 'payment_id', 'payments', 'cascade'],
        ['hostel_blocks', 'hostel_id', 'hostels', 'cascade'],
        ['hostel_rooms', 'block_id', 'hostel_blocks', 'cascade'],
        ['hostel_allocations', 'student_id', 'students', 'cascade'],
        ['hostel_allocations', 'room_id', 'hostel_rooms', 'cascade'],
        ['student_documents', 'student_id', 'students', 'cascade'],
        ['student_clearances', 'student_id', 'students', 'cascade'],
        ['student_clearances', 'clearance_type_id', 'clearance_types', 'restrict'],
        ['notifications', 'user_id', 'users', 'cascade'],
        ['notifications', 'template_id', 'notification_templates', 'restrict'],
        ['audit_logs', 'user_id', 'users', 'restrict'],
        ['moodle_sync_categories', 'academic_unit_id', 'academic_units', 'cascade'],
        ['moodle_sync_users', 'user_id', 'users', 'cascade'],
        ['moodle_sync_courses', 'course_offering_id', 'course_offerings', 'cascade'],
        ['moodle_sync_enrollments', 'enrollment_id', 'student_enrollments', 'cascade'],
        ['moodle_sync_enrollments', 'moodle_sync_user_id', 'moodle_sync_users', 'cascade'],
        ['moodle_sync_enrollments', 'moodle_sync_course_id', 'moodle_sync_courses', 'cascade'],
        ['moodle_sync_assessments', 'moodle_sync_course_id', 'moodle_sync_courses', 'cascade'],
        ['moodle_sync_grades', 'moodle_sync_course_id', 'moodle_sync_courses', 'cascade'],
        ['moodle_sync_grades', 'moodle_sync_user_id', 'moodle_sync_users', 'cascade'],
        ['moodle_sync_calendar_events', 'moodle_sync_course_id', 'moodle_sync_courses', 'cascade'],
        ['fee_generation_jobs', 'fee_type_id', 'fee_types', 'cascade'],
        ['application_academic_records', 'application_id', 'admission_applications', 'cascade'],
        ['admission_cycles', 'session_id', 'academic_sessions', 'cascade'],
        ['admission_cycle_requirements', 'admission_cycle_id', 'admission_cycles', 'cascade'],
        ['admission_cycle_requirements', 'program_id', 'programs', 'restrict'],
        ['academic_units', 'type_id', 'academic_unit_types', 'restrict'],
        ['academic_units', 'parent_id', 'academic_units', 'cascade'],
        ['academic_units', 'faculty_id', 'faculties', 'cascade'],
        ['academic_units', 'department_id', 'departments', 'cascade'],
        ['academic_units', 'program_id', 'programs', 'cascade'],
        ['academic_units', 'level_id', 'levels', 'restrict'],
        ['academic_units', 'semester_id', 'semesters', 'cascade'],
        ['academic_units', 'major_program_id', 'major_programs', 'cascade'],
        ['grading_schemes', 'major_program_id', 'major_programs', 'setNull'],
        ['term_result_summaries', 'student_id', 'students', 'cascade'],
        ['term_result_summaries', 'semester_id', 'semesters', 'restrict'],
        ['admission_step_definitions', 'major_program_id', 'major_programs', 'setNull'],
        ['admission_program_choices', 'user_id', 'users', 'cascade'],
        ['admission_program_choices', 'session_id', 'academic_sessions', 'restrict'],
        ['admission_program_choices', 'program_id', 'programs', 'restrict'],
        ['admission_program_choices', 'major_program_id', 'major_programs', 'setNull'],
        ['states', 'country_id', 'countries', 'restrict'],
        ['local_governments', 'state_id', 'states', 'restrict'],
        ['admission_form_fields', 'admission_step_definition_id', 'admission_step_definitions', 'cascade'],
        ['admission_form_fields', 'parent_field_id', 'admission_form_fields', 'cascade'],
        ['moodle_sync_cohorts', 'program_id', 'programs', 'cascade'],
        ['moodle_sync_cohorts', 'academic_session_id', 'academic_sessions', 'cascade'],
        ['moodle_sync_cohorts', 'level_id', 'levels', 'setNull'],
        ['moodle_sync_cohort_members', 'moodle_sync_cohort_id', 'moodle_sync_cohorts', 'cascade'],
        ['moodle_sync_cohort_members', 'moodle_sync_user_id', 'moodle_sync_users', 'cascade'],
        ['moodle_sync_reconcile_previews', 'created_by', 'users', 'cascade'],
        ['moodle_enrollment_drift', 'course_offering_id', 'course_offerings', 'setNull'],
        ['moodle_enrollment_drift', 'student_enrollment_id', 'student_enrollments', 'setNull'],
        ['moodle_enrollment_drift', 'portal_user_id', 'users', 'setNull'],
        ['moodle_enrollment_drift', 'resolved_by', 'users', 'setNull'],
        ['moodle_enrollment_drift_scans', 'started_by', 'users', 'setNull'],
        ['exam_schedules', 'course_offering_id', 'course_offerings', 'cascade'],
        ['exam_schedules', 'venue_id', 'venues', 'restrict'],
        ['cohorts', 'program_id', 'programs', 'restrict'],
        ['admission_stage_progress', 'user_id', 'users', 'cascade'],
        ['admission_stage_progress', 'session_id', 'academic_sessions', 'cascade'],
        ['admission_stage_progress', 'step_id', 'admission_step_definitions', 'cascade'],
        ['admission_sequence_rule_settings', 'major_program_id', 'major_programs', 'cascade'],
        ['admission_sequence_rule_settings', 'updated_by_user_id', 'users', 'restrict'],
        ['payment_gateway_logs', 'payment_id', 'payments', 'setNull'],
        ['moodle_sync_lecturer_assignments', 'offering_lecturer_id', 'course_offering_lecturers', 'cascade'],
        ['moodle_sync_lecturer_assignments', 'moodle_sync_user_id', 'moodle_sync_users', 'cascade'],
        ['moodle_sync_lecturer_assignments', 'moodle_sync_course_id', 'moodle_sync_courses', 'cascade'],
        ['result_policies', 'major_program_id', 'major_programs', 'cascade'],
        ['result_policies', 'default_grading_scheme_id', 'grading_schemes', 'setNull'],
        ['result_sheets', 'course_offering_id', 'course_offerings', 'cascade'],
        ['result_sheets', 'submitted_by', 'users', 'setNull'],
        ['result_sheets', 'approved_by', 'users', 'setNull'],
        ['moodle_grade_item_mappings', 'moodle_sync_course_id', 'moodle_sync_courses', 'cascade'],
        ['moodle_grade_item_mappings', 'mapped_by', 'users', 'setNull'],
        ['grade_adjustment_batches', 'course_offering_id', 'course_offerings', 'cascade'],
        ['grade_adjustment_batches', 'created_by', 'users', 'restrict'],
        ['grade_adjustment_batches', 'approved_by', 'users', 'setNull'],
        ['grade_adjustments', 'grade_id', 'grades', 'cascade'],
        ['grade_adjustments', 'batch_id', 'grade_adjustment_batches', 'cascade'],
        ['grade_adjustments', 'created_by', 'users', 'restrict'],
        ['grade_pull_jobs', 'semester_id', 'semesters', 'cascade'],
        ['grade_pull_jobs', 'major_program_id', 'major_programs', 'setNull'],
        ['grade_pull_jobs', 'requested_by', 'users', 'setNull'],
        ['promotion_policies', 'major_program_id', 'major_programs', 'cascade'],
        ['promotion_policies', 'carryover_fee_type_id', 'fee_types', 'setNull'],
        ['student_session_standings', 'student_id', 'students', 'cascade'],
        ['student_session_standings', 'academic_session_id', 'academic_sessions', 'cascade'],
        ['student_session_standings', 'program_id', 'programs', 'restrict'],
        ['student_session_standings', 'level_id', 'levels', 'restrict'],
        ['student_session_standings', 'next_level_id', 'levels', 'setNull'],
        ['student_session_standings', 'decided_by', 'users', 'setNull'],
        ['student_session_standings', 'debt_override_by', 'users', 'setNull'],
        ['student_session_standings', 'promotion_run_id', 'promotion_runs', 'setNull'],
        ['promotion_runs', 'major_program_id', 'major_programs', 'cascade'],
        ['promotion_runs', 'source_session_id', 'academic_sessions', 'restrict'],
        ['promotion_runs', 'target_session_id', 'academic_sessions', 'restrict'],
        ['promotion_runs', 'created_by', 'users', 'restrict'],
        ['promotion_runs', 'committed_by', 'users', 'setNull'],
        ['promotion_runs', 'reversed_by', 'users', 'setNull'],
        ['promotion_run_items', 'promotion_run_id', 'promotion_runs', 'cascade'],
        ['promotion_run_items', 'student_id', 'students', 'cascade'],
        ['promotion_run_items', 'source_standing_id', 'student_session_standings', 'setNull'],
        ['promotion_run_items', 'program_id', 'programs', 'restrict'],
        ['promotion_run_items', 'current_level_id', 'levels', 'restrict'],
        ['promotion_run_items', 'proposed_next_level_id', 'levels', 'setNull'],
        ['promotion_run_items', 'final_next_level_id', 'levels', 'setNull'],
        ['promotion_run_items', 'overridden_by', 'users', 'setNull'],
        ['payment_gateways', 'created_by', 'users', 'setNull'],
        ['payment_gateways', 'updated_by', 'users', 'setNull'],
        ['gateway_credentials', 'gateway_id', 'payment_gateways', 'cascade'],
        ['major_program_gateway_assignments', 'major_program_id', 'major_programs', 'cascade'],
        ['major_program_gateway_assignments', 'gateway_id', 'payment_gateways', 'setNull'],
        ['major_program_gateway_assignments', 'fallback_gateway_id', 'payment_gateways', 'setNull'],
        ['major_program_gateway_assignments', 'updated_by', 'users', 'setNull'],
        ['gateway_assignment_history', 'major_program_id', 'major_programs', 'setNull'],
        ['gateway_assignment_history', 'from_gateway_id', 'payment_gateways', 'setNull'],
        ['gateway_assignment_history', 'to_gateway_id', 'payment_gateways', 'setNull'],
        ['gateway_assignment_history', 'changed_by', 'users', 'setNull'],
        ['settlement_accounts', 'major_program_id', 'major_programs', 'setNull'],
        ['settlement_accounts', 'created_by', 'users', 'setNull'],
        ['settlement_account_gateway_links', 'settlement_account_id', 'settlement_accounts', 'cascade'],
        ['settlement_account_gateway_links', 'gateway_id', 'payment_gateways', 'cascade'],
        ['split_rules', 'major_program_id', 'major_programs', 'cascade'],
        ['split_rules', 'fee_type_id', 'fee_types', 'cascade'],
        ['split_rules', 'updated_by', 'users', 'setNull'],
        ['split_rule_entries', 'split_rule_id', 'split_rules', 'cascade'],
        ['split_rule_entries', 'settlement_account_id', 'settlement_accounts', 'restrict'],
        // Old-portal import (2026_11_11_000001) and student problems (2026_11_19_000002).
        ['legacy_migration_runs', 'started_by', 'users', 'setNull'],
        ['legacy_migration_issues', 'run_id', 'legacy_migration_runs', 'cascade'],
        ['legacy_migration_issues', 'resolved_by', 'users', 'setNull'],
        ['legacy_credo_payments', 'user_id', 'users', 'setNull'],
        ['legacy_credo_payments', 'invoice_id', 'invoices', 'setNull'],
        ['legacy_credo_payments', 'payment_id', 'payments', 'setNull'],
        ['user_problem_events', 'user_id', 'users', 'setNull'],
        ];
    }

    /**
     * Columns with no DB-level foreign key (TABLE_AUDIT.md's own "logical
     * reference" callout — a delete won't fail on them, but the reset must
     * still treat the ownership ones as real edges or it leaves orphans,
     * and the actor ones as real actor fix-ups or it leaves a dangling id
     * on a surviving row).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private static function logicalReferences(): array
    {
        return [
            ['grades', 'course_id', 'courses', 'restrict'],
            ['grades', 'approved_by', 'users', 'setNull'],
            ['attendance', 'student_id', 'students', 'restrict'],
            ['admission_applications', 'program_id', 'programs', 'restrict'],
            // Programme-scoped admission steps (2026_09_11_000003, indexed, no FK) —
            // added 2026-11-14 for structure smart delete (docs/structure-deletion).
            ['admission_step_definitions', 'program_id', 'programs', 'restrict'],
            ['admission_applications', 'reviewed_by', 'users', 'setNull'],
            ['departments', 'hod_user_id', 'users', 'setNull'],
            ['faculties', 'dean_user_id', 'users', 'setNull'],
            ['invoices', 'issued_by', 'users', 'setNull'],
            ['admissions', 'created_by', 'users', 'setNull'],
            ['announcements', 'published_by', 'users', 'setNull'],
        ];
    }
}
