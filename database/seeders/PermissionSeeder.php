<?php

namespace Database\Seeders;

use App\Models\Auth\Permission;
use App\Models\Auth\Role;
use Illuminate\Database\Seeder;

/**
 * Seeds the full permission catalog and role→permission assignments.
 *
 * Source: the live permission catalog and per-role assignments confirmed
 * against a real SUPER_ADMIN token against the qhub_backend_api sandbox
 * (see run_api's seed-data audit), corrected in two places the audit
 * flagged as wrong on the reference dump this was built from:
 *  - GUEST: dropped enrollment.view.own/create.own/drop.own and
 *    attendance.view.own (live guest only ever had the 5 baseline
 *    account/profile/dashboard permissions — the extra self-enrollment
 *    rows looked aspirational, not real).
 *  - ADMIN: added assessments.view/manage/sync (live admin already has
 *    these; the reference dump was missing them).
 *
 * SUPER_ADMIN is intentionally NOT hand-listed — per this project's
 * standing rule (RoleSeeder's own docblock: "the only role with
 * unconditional access"), it is synced to literally every permission in
 * the catalog below, so a newly added permission is automatically
 * available to super_admin without this seeder needing an update.
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::permissions() as $permission) {
            Permission::query()->updateOrCreate(
                ['name' => $permission['name']],
                [
                    'description' => $permission['description'],
                    'resource' => $permission['resource'],
                    'action' => $permission['action'],
                    'module' => $permission['module'],
                ]
            );
        }

        $this->syncRolePermissions();

        // Results-from-Moodle C6: authoritative results.* catalog + per-role set.
        ResultPermissions::upsertCatalog();
        ResultPermissions::syncRoles();

        // Session promotion (A47) §12: authoritative progression.*/standings.* catalog + per-role set.
        ProgressionPermissions::upsertCatalog();
        ProgressionPermissions::syncRoles();
    }

    private function syncRolePermissions(): void
    {
        $allPermissionIds = Permission::query()->pluck('id')->all();

        $superAdmin = Role::query()->where('name', 'super_admin')->first();
        if ($superAdmin instanceof Role) {
            $superAdmin->permissions()->sync($allPermissionIds);
        }

        foreach (self::rolePermissionNames() as $roleName => $permissionNames) {
            $role = Role::query()->where('name', $roleName)->first();

            if (! $role instanceof Role) {
                continue;
            }

            $permissionIds = Permission::query()
                ->whereIn('name', $permissionNames)
                ->pluck('id')
                ->all();

            $role->permissions()->sync($permissionIds);
        }
    }

    /**
     * @return list<array{name: string, description: string, resource: string, action: string, module: string}>
     */
    public static function permissions(): array
    {
        return [
            [
                'name' => 'dashboard.view',
                'description' => 'View the role-specific dashboard overview',
                'resource' => 'dashboard',
                'action' => 'view',
                'module' => 'dashboard',
            ],
            [
                'name' => 'app-config.view',
                'description' => 'View system app/setup configuration',
                'resource' => 'app-config',
                'action' => 'view',
                'module' => 'configurations',
            ],
            [
                'name' => 'app-config.manage',
                'description' => 'Edit system app/setup configuration',
                'resource' => 'app-config',
                'action' => 'manage',
                'module' => 'configurations',
            ],
            [
                'name' => 'feature-registry.view',
                'description' => 'View the catalog of registered features and their metadata',
                'resource' => 'feature-registry',
                'action' => 'view',
                'module' => 'configurations',
            ],
            [
                'name' => 'feature-registry.manage',
                'description' => 'Add, edit, or remove features and their dependency graph in the registry',
                'resource' => 'feature-registry',
                'action' => 'manage',
                'module' => 'configurations',
            ],
            [
                'name' => 'feature-flags.view',
                'description' => 'View which registered features are currently enabled for this instance',
                'resource' => 'feature-flags',
                'action' => 'view',
                'module' => 'configurations',
            ],
            [
                'name' => 'feature-flags.manage',
                'description' => 'Toggle registered features on or off for this instance',
                'resource' => 'feature-flags',
                'action' => 'manage',
                'module' => 'configurations',
            ],
            [
                'name' => 'academic-sessions.view',
                'description' => 'View academic sessions and semesters',
                'resource' => 'academic-sessions',
                'action' => 'view',
                'module' => 'academics',
            ],
            [
                'name' => 'academic-sessions.manage',
                'description' => 'Create, edit, or migrate academic sessions and semesters',
                'resource' => 'academic-sessions',
                'action' => 'manage',
                'module' => 'academics',
            ],
            [
                'name' => 'admissions.view',
                'description' => 'View admission applications',
                'resource' => 'admissions',
                'action' => 'view',
                'module' => 'academics',
            ],
            [
                'name' => 'admissions.review',
                'description' => 'Review and decide on submitted admission applications',
                'resource' => 'admissions',
                'action' => 'review',
                'module' => 'academics',
            ],
            [
                'name' => 'admissions.manage',
                'description' => 'Configure admission requirements, sessions, and workflow settings',
                'resource' => 'admissions',
                'action' => 'manage',
                'module' => 'academics',
            ],
            [
                'name' => 'course-structure.view',
                'description' => 'View program/course structure',
                'resource' => 'course-structure',
                'action' => 'view',
                'module' => 'academics',
            ],
            [
                'name' => 'course-structure.manage',
                'description' => 'Edit program/course structure, prerequisites, and credit units',
                'resource' => 'course-structure',
                'action' => 'manage',
                'module' => 'academics',
            ],
            [
                'name' => 'major-programs.manage',
                'description' => 'Create, update, or delete institution-level major programs',
                'resource' => 'major-programs',
                'action' => 'manage',
                'module' => 'academics',
            ],
            [
                // docs/structure-deletion/API_CONTRACT.md — smart delete of
                // structure records; super_admin only (granted via the
                // every-permission sync, never hand-listed for another role).
                'name' => 'structure.delete',
                'description' => 'Delete academic-structure records after reviewing and resolving every dependent record',
                'resource' => 'structure',
                'action' => 'delete',
                'module' => 'academics',
            ],
            [
                'name' => 'courses.view',
                'description' => 'View course catalog and offerings',
                'resource' => 'courses',
                'action' => 'view',
                'module' => 'academics',
            ],
            [
                'name' => 'courses.manage',
                'description' => 'Create, edit, or retire courses and course offerings',
                'resource' => 'courses',
                'action' => 'manage',
                'module' => 'academics',
            ],
            [
                'name' => 'assessments.view',
                'description' => 'View assessments synced from Moodle',
                'resource' => 'assessments',
                'action' => 'view',
                'module' => 'academics',
            ],
            [
                'name' => 'assessments.manage',
                'description' => 'Configure assessment visibility and settings',
                'resource' => 'assessments',
                'action' => 'manage',
                'module' => 'academics',
            ],
            [
                'name' => 'assessments.sync',
                'description' => 'Trigger or inspect Moodle assessment sync status',
                'resource' => 'assessments',
                'action' => 'sync',
                'module' => 'academics',
            ],
            [
                'name' => 'timetable.view',
                'description' => 'View class timetables',
                'resource' => 'timetable',
                'action' => 'view',
                'module' => 'academics',
            ],
            [
                'name' => 'timetable.manage',
                'description' => 'Create or edit class schedules',
                'resource' => 'timetable',
                'action' => 'manage',
                'module' => 'academics',
            ],
            [
                'name' => 'venue-schedule.view',
                'description' => 'Check venue availability for scheduling',
                'resource' => 'venue-schedule',
                'action' => 'view',
                'module' => 'academics',
            ],
            [
                'name' => 'enrollment.view.own',
                'description' => 'View own course enrollment records (student)',
                'resource' => 'enrollment',
                'action' => 'view.own',
                'module' => 'enrollment',
            ],
            [
                'name' => 'enrollment.create.own',
                'description' => 'Register (self-enroll) for open course offerings',
                'resource' => 'enrollment',
                'action' => 'create.own',
                'module' => 'enrollment',
            ],
            [
                'name' => 'enrollment.drop.own',
                'description' => 'Drop own course enrollment',
                'resource' => 'enrollment',
                'action' => 'drop.own',
                'module' => 'enrollment',
            ],
            [
                'name' => 'enrollment.view',
                'description' => 'View enrollment roster for assigned course offerings (tutor/HOD)',
                'resource' => 'enrollment',
                'action' => 'view',
                'module' => 'enrollment',
            ],
            [
                'name' => 'enrollment.view.all',
                'description' => 'View all student enrollment records',
                'resource' => 'enrollment',
                'action' => 'view.all',
                'module' => 'enrollment',
            ],
            [
                'name' => 'enrollment.manage',
                'description' => 'Enroll, bulk-enroll and drop students on their behalf',
                'resource' => 'enrollment',
                'action' => 'manage',
                'module' => 'enrollment',
            ],
            [
                'name' => 'attendance.record',
                'description' => 'Record and update attendance for assigned class schedules',
                'resource' => 'attendance',
                'action' => 'record',
                'module' => 'enrollment',
            ],
            [
                'name' => 'attendance.view.own',
                'description' => 'View own attendance summary (student)',
                'resource' => 'attendance',
                'action' => 'view.own',
                'module' => 'enrollment',
            ],
            [
                'name' => 'roles.view',
                'description' => 'View roles and their assigned permissions',
                'resource' => 'roles',
                'action' => 'view',
                'module' => 'user-management',
            ],
            [
                'name' => 'roles.manage',
                'description' => 'Create, edit, or delete roles',
                'resource' => 'roles',
                'action' => 'manage',
                'module' => 'user-management',
            ],
            [
                'name' => 'permissions.view',
                'description' => 'View the permission catalog',
                'resource' => 'permissions',
                'action' => 'view',
                'module' => 'user-management',
            ],
            [
                'name' => 'permissions.manage',
                'description' => 'Create, edit, or delete permissions and attach them to roles',
                'resource' => 'permissions',
                'action' => 'manage',
                'module' => 'user-management',
            ],
            [
                'name' => 'user-roles.assign',
                'description' => 'Assign a role to a user',
                'resource' => 'user-roles',
                'action' => 'assign',
                'module' => 'user-management',
            ],
            [
                'name' => 'user-roles.revoke',
                'description' => 'Revoke a role from a user',
                'resource' => 'user-roles',
                'action' => 'revoke',
                'module' => 'user-management',
            ],
            [
                'name' => 'users.view',
                'description' => 'View the full user directory',
                'resource' => 'users',
                'action' => 'view',
                'module' => 'user-management',
            ],
            [
                'name' => 'users.manage',
                'description' => 'Create, edit, deactivate, or delete user accounts',
                'resource' => 'users',
                'action' => 'manage',
                'module' => 'user-management',
            ],
            [
                'name' => 'students.view',
                'description' => 'View student records',
                'resource' => 'students',
                'action' => 'view',
                'module' => 'user-management',
            ],
            [
                'name' => 'students.manage',
                'description' => 'Create or edit student records',
                'resource' => 'students',
                'action' => 'manage',
                'module' => 'user-management',
            ],
            [
                'name' => 'tutors.view',
                'description' => 'View tutor/lecturer records',
                'resource' => 'tutors',
                'action' => 'view',
                'module' => 'user-management',
            ],
            [
                'name' => 'tutors.manage',
                'description' => 'Create or edit tutor/lecturer records',
                'resource' => 'tutors',
                'action' => 'manage',
                'module' => 'user-management',
            ],
            [
                'name' => 'staff.view',
                'description' => 'View non-academic staff records',
                'resource' => 'staff',
                'action' => 'view',
                'module' => 'user-management',
            ],
            [
                'name' => 'staff.manage',
                'description' => 'Create or edit non-academic staff records',
                'resource' => 'staff',
                'action' => 'manage',
                'module' => 'user-management',
            ],
            [
                'name' => 'departments.view',
                'description' => 'View faculties and departments',
                'resource' => 'departments',
                'action' => 'view',
                'module' => 'user-management',
            ],
            [
                'name' => 'departments.manage',
                'description' => 'Create or edit faculties and departments',
                'resource' => 'departments',
                'action' => 'manage',
                'module' => 'user-management',
            ],
            [
                'name' => 'financial-summary.view',
                'description' => 'View aggregate financial summary dashboards',
                'resource' => 'financial-summary',
                'action' => 'view',
                'module' => 'finance',
            ],
            [
                'name' => 'financial-transactions.view',
                'description' => 'View individual payment transactions',
                'resource' => 'financial-transactions',
                'action' => 'view',
                'module' => 'finance',
            ],
            [
                'name' => 'financial-transactions.manage',
                'description' => 'Reconcile, refund, or annotate payment transactions',
                'resource' => 'financial-transactions',
                'action' => 'manage',
                'module' => 'finance',
            ],
            [
                'name' => 'fee-management.view',
                'description' => 'View fee types and invoices',
                'resource' => 'fee-management',
                'action' => 'view',
                'module' => 'finance',
            ],
            [
                'name' => 'fee-management.manage',
                'description' => 'Create or edit fee types, invoices, and fee structures',
                'resource' => 'fee-management',
                'action' => 'manage',
                'module' => 'finance',
            ],
            [
                'name' => 'fee-management.waive',
                'description' => 'Waive or forgive a student invoice balance (scholarship, billing correction) — BURSARY only',
                'resource' => 'fee-management',
                'action' => 'waive',
                'module' => 'finance',
            ],
            [
                'name' => 'payments.view',
                'description' => 'View payment records across all students',
                'resource' => 'payments',
                'action' => 'view',
                'module' => 'finance',
            ],
            [
                'name' => 'payments.make',
                'description' => 'Initiate a payment (student-facing)',
                'resource' => 'payments',
                'action' => 'make',
                'module' => 'finance',
            ],
            [
                'name' => 'grades-summary.view',
                'description' => 'View aggregate grade/GPA summary charts',
                'resource' => 'grades-summary',
                'action' => 'view',
                'module' => 'grades',
            ],
            [
                'name' => 'results.view',
                'description' => 'View student results',
                'resource' => 'results',
                'action' => 'view',
                'module' => 'grades',
            ],
            [
                'name' => 'results.submit',
                'description' => 'Submit course results for approval (tutor-facing)',
                'resource' => 'results',
                'action' => 'submit',
                'module' => 'grades',
            ],
            [
                'name' => 'results.manage',
                'description' => 'Edit or override submitted results',
                'resource' => 'results',
                'action' => 'manage',
                'module' => 'grades',
            ],
            [
                'name' => 'results.publish',
                'description' => 'Publish approved results to students',
                'resource' => 'results',
                'action' => 'publish',
                'module' => 'grades',
            ],
            [
                'name' => 'results.view.all',
                'description' => 'View all results',
                'resource' => 'results',
                'action' => 'view.all',
                'module' => 'grades',
            ],
            [
                'name' => 'results.export',
                'description' => 'Export grade/result reports and tables',
                'resource' => 'results',
                'action' => 'export',
                'module' => 'grades',
            ],
            [
                'name' => 'results.approve',
                'description' => 'Approve tutor-submitted results before publishing (HOD-facing)',
                'resource' => 'results',
                'action' => 'approve',
                'module' => 'grades',
            ],
            [
                'name' => 'gradebook.view',
                'description' => 'View the gradebook for assigned courses',
                'resource' => 'gradebook',
                'action' => 'view',
                'module' => 'grades',
            ],
            [
                'name' => 'gradebook.manage',
                'description' => 'Enter or edit CA/exam scores in the gradebook',
                'resource' => 'gradebook',
                'action' => 'manage',
                'module' => 'grades',
            ],
            [
                'name' => 'grade-reports.view',
                'description' => 'View departmental/faculty grade reports',
                'resource' => 'grade-reports',
                'action' => 'view',
                'module' => 'grades',
            ],
            [
                'name' => 'audit-logs.view',
                'description' => 'View system audit logs',
                'resource' => 'audit-logs',
                'action' => 'view',
                'module' => 'audit',
            ],
            [
                'name' => 'audit-logs.export',
                'description' => 'Export audit logs for external review',
                'resource' => 'audit-logs',
                'action' => 'export',
                'module' => 'audit',
            ],
            [
                'name' => 'notifications.view',
                'description' => 'View sent notifications',
                'resource' => 'notifications',
                'action' => 'view',
                'module' => 'communications',
            ],
            [
                'name' => 'notifications.manage',
                'description' => 'Compose and send notifications/broadcasts',
                'resource' => 'notifications',
                'action' => 'manage',
                'module' => 'communications',
            ],
            [
                'name' => 'announcements.view',
                'description' => 'View published announcements',
                'resource' => 'announcements',
                'action' => 'view',
                'module' => 'communications',
            ],
            [
                'name' => 'announcements.manage',
                'description' => 'Create, edit, or publish announcements',
                'resource' => 'announcements',
                'action' => 'manage',
                'module' => 'communications',
            ],
            [
                'name' => 'messages.view',
                'description' => 'View direct messages',
                'resource' => 'messages',
                'action' => 'view',
                'module' => 'communications',
            ],
            [
                'name' => 'messages.send',
                'description' => 'Send a direct message',
                'resource' => 'messages',
                'action' => 'send',
                'module' => 'communications',
            ],
            [
                'name' => 'calendar-events.view',
                'description' => 'View calendar events',
                'resource' => 'calendar-events',
                'action' => 'view',
                'module' => 'communications',
            ],
            [
                'name' => 'calendar-events.manage',
                'description' => 'Create or edit calendar events',
                'resource' => 'calendar-events',
                'action' => 'manage',
                'module' => 'communications',
            ],
            [
                'name' => 'analytics.view',
                'description' => 'View system-wide analytics dashboards',
                'resource' => 'analytics',
                'action' => 'view',
                'module' => 'system',
            ],
            [
                'name' => 'system-config.view',
                'description' => 'View system configuration values',
                'resource' => 'system-config',
                'action' => 'view',
                'module' => 'system',
            ],
            [
                'name' => 'system-config.manage',
                'description' => 'Edit system configuration values',
                'resource' => 'system-config',
                'action' => 'manage',
                'module' => 'system',
            ],
            [
                'name' => 'moodle-sync.view',
                'description' => 'View Moodle sync mappings, status, and read-only synced data (categories, users, courses, enrollments, assessments, grades, calendar)',
                'resource' => 'moodle-sync',
                'action' => 'view',
                'module' => 'moodle-sync',
            ],
            [
                'name' => 'moodle-sync.push',
                'description' => 'Push portal entities (categories, users, courses, enrollments) to Moodle',
                'resource' => 'moodle-sync',
                'action' => 'push',
                'module' => 'moodle-sync',
            ],
            [
                'name' => 'moodle-sync.pull',
                'description' => 'Pull data from Moodle into the portal',
                'resource' => 'moodle-sync',
                'action' => 'pull',
                'module' => 'moodle-sync',
            ],
            [
                'name' => 'moodle-sync.manage',
                'description' => 'Full control over Moodle sync configuration, including deleting sync mappings',
                'resource' => 'moodle-sync',
                'action' => 'manage',
                'module' => 'moodle-sync',
            ],
            [
                'name' => 'moodle-sync.reset',
                'description' => 'Delete and optionally re-pull cached Moodle sync data (assessments, calendar, grades) — destructive, kept separate from moodle-sync.pull',
                'resource' => 'moodle-sync',
                'action' => 'reset',
                'module' => 'moodle-sync',
            ],
            [
                'name' => 'moodle-sync.drift.resolve',
                'description' => 'Resolve Moodle enrollment drift: dismiss or reopen drift items, and remove Moodle-only enrollments from a Moodle course',
                'resource' => 'moodle-sync',
                'action' => 'drift.resolve',
                'module' => 'moodle-sync',
            ],
            [
                'name' => 'profile.view',
                'description' => 'View own profile',
                'resource' => 'profile',
                'action' => 'view',
                'module' => 'account',
            ],
            [
                'name' => 'profile.update',
                'description' => 'Edit own profile details',
                'resource' => 'profile',
                'action' => 'update',
                'module' => 'account',
            ],
            [
                'name' => 'account-settings.view',
                'description' => 'View own account settings',
                'resource' => 'account-settings',
                'action' => 'view',
                'module' => 'account',
            ],
            [
                'name' => 'account-settings.update',
                'description' => 'Edit own account settings',
                'resource' => 'account-settings',
                'action' => 'update',
                'module' => 'account',
            ],
            [
                'name' => 'my-application.view',
                'description' => 'View own admission application status',
                'resource' => 'my-application',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-application.submit',
                'description' => 'Submit or update own admission application',
                'resource' => 'my-application',
                'action' => 'submit',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-courses.view',
                'description' => 'View own enrolled courses',
                'resource' => 'my-courses',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-timetable.view',
                'description' => 'View own class timetable',
                'resource' => 'my-timetable',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-assessments.view',
                'description' => 'View own pending assessments',
                'resource' => 'my-assessments',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-assessments.submit',
                'description' => 'Submit own assessment/assignment work',
                'resource' => 'my-assessments',
                'action' => 'submit',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-results.view',
                'description' => 'View own results',
                'resource' => 'my-results',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-grades.view',
                'description' => 'View own grades and CGPA history',
                'resource' => 'my-grades',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-payments.view',
                'description' => 'View own payment history',
                'resource' => 'my-payments',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-payments.make',
                'description' => 'Make a payment against own invoice',
                'resource' => 'my-payments',
                'action' => 'make',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-documents.view',
                'description' => 'View own uploaded documents and their verification status',
                'resource' => 'my-documents',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-documents.upload',
                'description' => 'Upload own documents (birth certificate, results, transcript, etc.) for verification',
                'resource' => 'my-documents',
                'action' => 'upload',
                'module' => 'student-portal',
            ],
            [
                'name' => 'my-hostel.view',
                'description' => 'View own hostel room allocation and allocation history',
                'resource' => 'my-hostel',
                'action' => 'view',
                'module' => 'student-portal',
            ],
            [
                'name' => 'course-assignments.view',
                'description' => 'View own assigned course offerings',
                'resource' => 'course-assignments',
                'action' => 'view',
                'module' => 'teaching',
            ],
            [
                'name' => 'teaching-resources.view',
                'description' => 'View own uploaded teaching resources',
                'resource' => 'teaching-resources',
                'action' => 'view',
                'module' => 'teaching',
            ],
            [
                'name' => 'teaching-resources.manage',
                'description' => 'Upload or edit teaching resources',
                'resource' => 'teaching-resources',
                'action' => 'manage',
                'module' => 'teaching',
            ],
            [
                'name' => 'documents.view',
                'description' => 'View student documents — list, detail, by student, and download',
                'resource' => 'documents',
                'action' => 'view',
                'module' => 'documents',
            ],
            [
                'name' => 'documents.verify',
                'description' => 'Verify or reject a student\'s uploaded document',
                'resource' => 'documents',
                'action' => 'verify',
                'module' => 'documents',
            ],
            [
                'name' => 'documents.manage',
                'description' => 'Update document metadata, or delete any document record',
                'resource' => 'documents',
                'action' => 'manage',
                'module' => 'documents',
            ],
            [
                'name' => 'hostels.view',
                'description' => 'View hostels, blocks, rooms, vacancies, and room allocations',
                'resource' => 'hostels',
                'action' => 'view',
                'module' => 'hostel',
            ],
            [
                'name' => 'hostels.manage',
                'description' => 'Create, edit, or deactivate hostels, blocks, and rooms',
                'resource' => 'hostels',
                'action' => 'manage',
                'module' => 'hostel',
            ],
            [
                'name' => 'hostels.allocate',
                'description' => 'Allocate or vacate a student\'s room assignment',
                'resource' => 'hostels',
                'action' => 'allocate',
                'module' => 'hostel',
            ],
            [
                'name' => 'clearance.view',
                'description' => 'View clearance types and clearance requests',
                'resource' => 'clearance',
                'action' => 'view',
                'module' => 'clearance',
            ],
            [
                'name' => 'clearance.request',
                'description' => 'Request clearance for yourself',
                'resource' => 'clearance',
                'action' => 'request',
                'module' => 'clearance',
            ],
            [
                'name' => 'clearance.approve',
                'description' => 'Approve or reject clearance requests',
                'resource' => 'clearance',
                'action' => 'approve',
                'module' => 'clearance',
            ],
            [
                'name' => 'clearance.manage',
                'description' => 'Create, edit, or deactivate clearance types',
                'resource' => 'clearance',
                'action' => 'manage',
                'module' => 'clearance',
            ],
        ];
    }

    /**
     * @return array<string, list<string>> role name => ['resource.action', ...]
     */
    public static function rolePermissionNames(): array
    {
        return [
            'guest' => [
                'account-settings.update',
                'account-settings.view',
                'dashboard.view',
                'profile.update',
                'profile.view',
            ],
            'student' => [
                'account-settings.update',
                'account-settings.view',
                'attendance.view.own',
                'calendar-events.view',
                'clearance.request',
                'clearance.view',
                'dashboard.view',
                'enrollment.create.own',
                'enrollment.drop.own',
                'enrollment.view.own',
                'my-application.submit',
                'my-application.view',
                'my-assessments.submit',
                'my-assessments.view',
                'my-courses.view',
                'my-documents.upload',
                'my-documents.view',
                'my-grades.view',
                'my-hostel.view',
                'my-payments.make',
                'my-payments.view',
                'my-results.view',
                'my-timetable.view',
                'notifications.view',
                'profile.update',
                'profile.view',
            ],
            'tutor' => [
                'account-settings.update',
                'account-settings.view',
                'assessments.manage',
                'assessments.view',
                'attendance.record',
                'calendar-events.view',
                'course-assignments.view',
                'dashboard.view',
                'enrollment.view',
                'gradebook.view',
                'notifications.view',
                'profile.update',
                'profile.view',
                'results.export',
                // B13 item 1 (2026-09-26, SECURITY) — results.submit removed:
                // this hardcoded list's own sync() runs BEFORE ResultPermissions::
                // syncRoles() below and uses the destructive Eloquent sync()
                // (replaces the whole pivot), while ResultPermissions only
                // ADDS via syncWithoutDetaching() — so a stale results.*/
                // gradebook.* entry left here survives every reseed no matter
                // what ResultPermissions says is authoritative. Tutors grade
                // only in Moodle (C6) and must hold no results write
                // permission at all; ResultPermissions::roleMap() is the
                // single source of truth for tutor's results.* set
                // (results.view, results.export) — don't re-add results.submit
                // or gradebook.manage here.
                'teaching-resources.manage',
                'teaching-resources.view',
                'timetable.view',
            ],
            'hod' => [
                'account-settings.update',
                'account-settings.view',
                'assessments.manage',
                'assessments.view',
                'attendance.record',
                'calendar-events.view',
                'course-assignments.view',
                'dashboard.view',
                'enrollment.view',
                'gradebook.view',
                'notifications.view',
                'profile.update',
                'profile.view',
                // B13 item 1 (2026-09-26, SECURITY) — results.approve removed,
                // same reasoning as tutor's own note just above: this list's
                // sync() runs before ResultPermissions::syncRoles(), whose
                // syncWithoutDetaching() can only add, never remove a stale
                // entry left here. HOD no longer holds results.approve
                // (ResultPermissions::roleMap() keeps results.submit for hod,
                // but never results.approve) — don't re-add it here, and
                // never add gradebook.manage for the same reason.
                'results.export',
                'results.submit',
                'teaching-resources.manage',
                'teaching-resources.view',
                'timetable.view',
            ],
            'dean' => [
                'academic-sessions.manage',
                'academic-sessions.view',
                'account-settings.update',
                'account-settings.view',
                'admissions.manage',
                'admissions.review',
                'admissions.view',
                'analytics.view',
                'announcements.manage',
                'announcements.view',
                'clearance.view',
                'course-structure.manage',
                'course-structure.view',
                'courses.manage',
                'courses.view',
                'dashboard.view',
                'documents.view',
                'fee-management.manage',
                'fee-management.view',
                'financial-summary.view',
                'financial-transactions.manage',
                'financial-transactions.view',
                'grades-summary.view',
                'hostels.view',
                'profile.update',
                'profile.view',
                'results.export',
                'results.manage',
                'results.publish',
                'results.view',
                'results.view.all',
                'staff.manage',
                'staff.view',
                'students.manage',
                'students.view',
                'tutors.manage',
                'tutors.view',
                'users.view',
            ],
            'bursary' => [
                'account-settings.update',
                'account-settings.view',
                'dashboard.view',
                'fee-management.manage',
                'fee-management.view',
                'fee-management.waive',
                // financial-summary.view / financial-transactions.view — added
                // 2026-09-12 per the BURSARY/DIRECTOR 403 bug report: BURSARY's
                // own fee-management dashboard calls /fees/reports/summary and
                // /fees/invoices/overdue, both gated on financial-summary.view.
                'financial-summary.view',
                'financial-transactions.manage',
                'financial-transactions.view',
                'profile.update',
                'profile.view',
            ],
            'director' => [
                'account-settings.update',
                'account-settings.view',
                'dashboard.view',
                // enrollment.view.all / users.view — added 2026-09-12 per the
                // BURSARY/DIRECTOR 403 bug report: DIRECTOR's Dashboard and
                // Scholars pages call /enrollments/trend and /users/stats,
                // gated on these.
                'enrollment.view.all',
                'fee-management.manage',
                'fee-management.view',
                'financial-summary.view',
                'financial-transactions.view',
                'grade-reports.view',
                'profile.update',
                'profile.view',
                'results.view.all',
                'students.view',
                'tutors.view',
                'users.view',
            ],
            'staff' => [
                'account-settings.update',
                'account-settings.view',
                'announcements.manage',
                'announcements.view',
                'clearance.approve',
                'clearance.view',
                'dashboard.view',
                'departments.view',
                'documents.verify',
                'documents.view',
                'enrollment.manage',
                'enrollment.view',
                'hostels.view',
                'messages.send',
                'messages.view',
                'profile.update',
                'profile.view',
                'students.view',
            ],
            'admin' => [
                'academic-sessions.manage',
                'academic-sessions.view',
                'account-settings.update',
                'account-settings.view',
                'admissions.manage',
                'admissions.review',
                'admissions.view',
                'analytics.view',
                'announcements.manage',
                'announcements.view',
                'assessments.manage',
                'assessments.sync',
                'assessments.view',
                'attendance.record',
                'attendance.view.own',
                'calendar-events.manage',
                'calendar-events.view',
                'clearance.approve',
                'clearance.manage',
                'clearance.view',
                'major-programs.manage',
                'course-structure.manage',
                'course-structure.view',
                'courses.manage',
                'courses.view',
                'dashboard.view',
                'documents.manage',
                'documents.verify',
                'documents.view',
                'enrollment.create.own',
                'enrollment.drop.own',
                'enrollment.manage',
                'enrollment.view',
                'enrollment.view.all',
                'enrollment.view.own',
                'fee-management.manage',
                'fee-management.view',
                'financial-transactions.view',
                'grades-summary.view',
                'hostels.allocate',
                'hostels.manage',
                'hostels.view',
                'notifications.manage',
                'notifications.view',
                'profile.update',
                'profile.view',
                'results.export',
                'results.manage',
                'results.publish',
                'results.view',
                'results.view.all',
                'staff.manage',
                'staff.view',
                'students.manage',
                'students.view',
                'timetable.manage',
                'timetable.view',
                'tutors.manage',
                'tutors.view',
                'users.view',
            ],
            'applicant' => [
                'account-settings.update',
                'account-settings.view',
                'dashboard.view',
                'my-application.submit',
                'my-application.view',
                'my-documents.upload',
                'my-documents.view',
                'my-payments.make',
                'my-payments.view',
                'profile.update',
                'profile.view',
            ],
        ];
    }
}
