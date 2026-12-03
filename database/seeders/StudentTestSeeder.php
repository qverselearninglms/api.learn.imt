<?php

namespace Database\Seeders;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Admission\Admission;
use App\Models\Admission\AdmissionApplication;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Standalone dev-only fixture seeder — not wired into `DatabaseSeeder`, run
 * on demand. Builds its own roles/faculty/department/program/session from
 * scratch (via `create()`, not `updateOrCreate()`) plus one admin and five
 * fully admitted students with invoices, so a fresh local DB has enough
 * realistic data to exercise the enrollment/payment/academic flows by hand.
 */
class StudentTestSeeder extends Seeder
{
    /** Creates the admin, base academic structure, and five test students end-to-end. */
    public function run(): void
    {
        // ─── 1. Admin user (for testing authenticated requests) ─────
        $admin = User::query()->create([
            'email' => 'admin@qhub.test',
            'username' => 'admin',
            'password_hash' => Hash::make('password'),
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'is_active' => true,
            'is_verified' => true,
        ]);

        $adminRole = Role::query()->create(['name' => 'admin', 'description' => 'Administrator']);
        $studentRole = Role::query()->create(['name' => 'student', 'description' => 'Student']);
        Role::query()->create(['name' => 'staff', 'description' => 'Staff']);
        Role::query()->create(['name' => 'tutor', 'description' => 'Tutor']);

        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => $adminRole->id]);

        // ─── 2. Academic structure ─────────────────��────────────────
        $faculty = Faculty::query()->create([
            'name' => 'Faculty of Sciences',
            'code' => 'SCI',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'faculty_id' => $faculty->id,
            'name' => 'Computer Science',
            'code' => 'CSC',
            'is_active' => true,
        ]);

        $department2 = Department::query()->create([
            'faculty_id' => $faculty->id,
            'name' => 'Mathematics',
            'code' => 'MTH',
            'is_active' => true,
        ]);

        $program = Program::query()->create([
            'department_id' => $department->id,
            'name' => 'Computer Science',
            'code' => 'CSC',
            'degree_type' => 'B.Sc',
            'duration_years' => 4,
            'min_credit_units' => 120,
            'is_active' => true,
        ]);

        $program2 = Program::query()->create([
            'department_id' => $department2->id,
            'name' => 'Mathematics',
            'code' => 'MTH',
            'degree_type' => 'B.Sc',
            'duration_years' => 4,
            'min_credit_units' => 120,
            'is_active' => true,
        ]);

        $level100 = Level::query()->create(['name' => '100 Level', 'numeric_value' => 100]);
        $level200 = Level::query()->create(['name' => '200 Level', 'numeric_value' => 200]);
        Level::query()->create(['name' => '300 Level', 'numeric_value' => 300]);
        Level::query()->create(['name' => '400 Level', 'numeric_value' => 400]);

        $session = AcademicSession::query()->create([
            'name' => '2025/2026',
            'start_date' => '2025-09-01',
            'end_date' => '2026-07-31',
            'is_active' => true,
        ]);

        Semester::query()->create([
            'academic_session_id' => $session->id,
            'name' => 'First Semester',
            'start_date' => '2025-09-01',
            'end_date' => '2026-01-31',
            'is_active' => true,
            'registration_start' => '2025-08-15',
            'registration_end' => '2025-09-30',
        ]);

        // ─── 3. Fee type (for invoice backfill test) ────────────────
        $tuitionFee = FeeType::query()->create([
            'name' => 'Tuition Fee',
            'description' => 'Tuition fee for the session',
            'amount' => 195000.00,
            'is_recurring' => true,
            'is_active' => true,
        ]);

        // ─── 4. Five student users with full admission pipeline ─────
        $students = [
            [
                'first_name' => 'Adebayo',
                'last_name' => 'Ogunlesi',
                'email' => 'adebayo@qhub.test',
                'gender' => 'MALE',
                'program' => $program,
                'level' => $level100,
                'state' => 'Lagos',
                'lga' => 'Ikeja',
                'status' => 'ACTIVE',
            ],
            [
                'first_name' => 'Chioma',
                'last_name' => 'Nwosu',
                'email' => 'chioma@qhub.test',
                'gender' => 'FEMALE',
                'program' => $program,
                'level' => $level100,
                'state' => 'Anambra',
                'lga' => 'Awka South',
                'status' => 'ACTIVE',
            ],
            [
                'first_name' => 'Ibrahim',
                'last_name' => 'Musa',
                'email' => 'ibrahim@qhub.test',
                'gender' => 'MALE',
                'program' => $program2,
                'level' => $level100,
                'state' => 'Kano',
                'lga' => 'Kano Municipal',
                'status' => 'ACTIVE',
            ],
            [
                'first_name' => 'Fatima',
                'last_name' => 'Bello',
                'email' => 'fatima@qhub.test',
                'gender' => 'FEMALE',
                'program' => $program,
                'level' => $level200,
                'state' => 'Kaduna',
                'lga' => 'Kaduna North',
                'status' => 'ACTIVE',
            ],
            [
                'first_name' => 'Emmanuel',
                'last_name' => 'Eze',
                'email' => 'emmanuel@qhub.test',
                'gender' => 'MALE',
                'program' => $program2,
                'level' => $level200,
                'state' => 'Enugu',
                'lga' => 'Enugu East',
                'status' => 'SUSPENDED',
            ],
        ];

        foreach ($students as $i => $s) {
            $seq = $i + 1;

            // Create user
            $user = User::query()->create([
                'email' => $s['email'],
                'username' => strtolower($s['first_name']) . $seq,
                'password_hash' => Hash::make('password'),
                'first_name' => $s['first_name'],
                'last_name' => $s['last_name'],
                'phone_number' => '080' . str_pad((string) (10000000 + $seq), 8, '0', STR_PAD_LEFT),
                'is_active' => true,
                'is_verified' => true,
            ]);

            // Assign student role
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => $studentRole->id]);

            // Create admission application
            $application = AdmissionApplication::query()->create([
                'user_id' => $user->id,
                'application_number' => 'APP-2025-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT),
                'session_id' => $session->id,
                'program_id' => $s['program']->id,
                'entry_mode' => 'UTME',
                'first_name' => $s['first_name'],
                'last_name' => $s['last_name'],
                'email' => $s['email'],
                'phone_number' => $user->phone_number,
                'date_of_birth' => '2000-0' . $seq . '-15',
                'gender' => $s['gender'],
                'nationality' => 'Nigerian',
                'state_of_origin' => $s['state'],
                'lga_of_origin' => $s['lga'],
                'religion' => 'Christianity',
                'hometown' => $s['state'],
                'hometown_address' => $seq . ' Main Street, ' . $s['state'],
                'contact_address' => $seq . ' Campus Road, Lagos',
                'next_of_kin_name' => 'Guardian of ' . $s['first_name'],
                'next_of_kin_relationship' => 'Parent',
                'next_of_kin_phone_number' => '090' . str_pad((string) (10000000 + $seq), 8, '0', STR_PAD_LEFT),
                'next_of_kin_address' => $seq . ' Guardian Street, ' . $s['state'],
                'start_term' => '2025/2026',
                'study_mode' => 'online',
                'agreed_to_terms' => true,
                'status' => 'approved',
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            // Create admission offer (ACCEPTED)
            $matricNumber = strtoupper($s['program']->code) . '/2025/' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);

            $admission = Admission::query()->create([
                'application_id' => $application->id,
                'matric_number' => $matricNumber,
                'admission_number' => 'ADM-2025-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT),
                'program_id' => $s['program']->id,
                'level_id' => $s['level']->id,
                'session_id' => $session->id,
                'admission_date' => '2025-08-01',
                'admission_type' => 'merit',
                'status' => 'ACCEPTED',
                'created_by' => $admin->id,
            ]);

            // Create student record
            Student::query()->create([
                'user_id' => $user->id,
                'admission_id' => $admission->id,
                'matric_number' => $matricNumber,
                'program_id' => $s['program']->id,
                'current_level_id' => $s['level']->id,
                'entry_mode' => 'UTME',
                'mode_of_study' => 'DISTANCE',
                'admission_date' => '2025-08-01',
                'status' => $s['status'],
                'date_of_birth' => '2000-0' . $seq . '-15',
                'gender' => $s['gender'],
                'nationality' => 'Nigerian',
                'state_of_origin' => $s['state'],
                'lga_of_origin' => $s['lga'],
                'religion' => 'Christianity',
                'permanent_address' => $seq . ' Main Street, ' . $s['state'],
                'contact_address' => $seq . ' Campus Road, Lagos',
                'guardian_name' => 'Guardian of ' . $s['first_name'],
                'guardian_phone' => '090' . str_pad((string) (10000000 + $seq), 8, '0', STR_PAD_LEFT),
                'guardian_address' => $seq . ' Guardian Street, ' . $s['state'],
            ]);

            // Create a tuition invoice for each student
            Invoice::query()->create([
                'user_id' => $user->id,
                'student_id' => Student::query()->where('user_id', $user->id)->value('id'),
                'invoice_number' => 'INV-2025-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT),
                'fee_type_id' => $tuitionFee->id,
                'amount' => 195000.00,
                'due_date' => '2025-10-31',
                'status' => 'PAID',
                'issued_by' => $admin->id,
            ]);
        }

        // ─── 5. Print the admin token ────────────���──────────────────
        $this->command->newLine();
        $this->command->info('=== TEST DATA SEEDED ===');
        $this->command->newLine();
        $this->command->info('Admin email: admin@qhub.test');
        $this->command->info('Password:    password');
        $this->command->info('Get a token via: POST /api/v1/auth/login {"emailOrUsername": "admin@qhub.test", "password": "password"}');
        $this->command->newLine();
        $this->command->table(
            ['#', 'Name', 'Matric', 'Program', 'Level', 'Status'],
            [
                [1, 'Adebayo Ogunlesi', 'CSC/2025/001', 'CSC', '100', 'ACTIVE'],
                [2, 'Chioma Nwosu', 'CSC/2025/002', 'CSC', '100', 'ACTIVE'],
                [3, 'Ibrahim Musa', 'MTH/2025/003', 'MTH', '100', 'ACTIVE'],
                [4, 'Fatima Bello', 'CSC/2025/004', 'CSC', '200', 'ACTIVE'],
                [5, 'Emmanuel Eze', 'MTH/2025/005', 'MTH', '200', 'SUSPENDED'],
            ]
        );
    }
}
