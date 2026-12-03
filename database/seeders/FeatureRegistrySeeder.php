<?php

namespace Database\Seeders;

use App\Models\Configuration\FeatureRegistry;
use Illuminate\Database\Seeder;

/**
 * Seeds the feature_registry catalog (GET/POST /portal-settings/registry)
 * from src/config/featureRegistry.ts's FEATURE_REGISTRY — the live catalog
 * every route/nav-item gate in the frontend checks against by `key`. Not
 * launch-blocking on its own (useFeature.ts falls back to each feature's
 * own defaultEnabled when no row exists), but the admin's Feature
 * Registry/Feature Flags screens show nothing until this is seeded.
 *
 * feature_registry's schema (2026_08_11_000001_create_feature_registry_table)
 * only has key/label/category/dependencies/default_enabled — no
 * description or immutable column — so those two fields from the frontend
 * catalog aren't persisted here.
 */
class FeatureRegistrySeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::rows() as $row) {
            FeatureRegistry::query()->updateOrCreate(
                ['key' => $row['key']],
                [
                    'label' => $row['label'],
                    'category' => $row['category'],
                    'dependencies' => $row['dependencies'],
                    'default_enabled' => $row['default_enabled'],
                ]
            );
        }
    }

    /**
     * @return list<array{key: string, label: string, category: string, dependencies: list<string>, default_enabled: bool}>
     */
    public static function rows(): array
    {
        return [
            ['key' => 'landing_page', 'label' => 'Landing Page', 'category' => 'core', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'registration', 'label' => 'Registration', 'category' => 'core', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'password_auth', 'label' => 'Password Authentication', 'category' => 'authentication', 'dependencies' => ['registration'], 'default_enabled' => true],
            ['key' => 'otp_auth', 'label' => 'OTP Authentication', 'category' => 'authentication', 'dependencies' => ['registration'], 'default_enabled' => true],
            ['key' => 'role_permissions', 'label' => 'Roles and Permissions', 'category' => 'access', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'admission', 'label' => 'Admission System', 'category' => 'admissions', 'dependencies' => ['registration'], 'default_enabled' => true],
            ['key' => 'payment', 'label' => 'Payment System', 'category' => 'finance', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'fee_management', 'label' => 'Fee Management', 'category' => 'finance', 'dependencies' => ['payment'], 'default_enabled' => true],
            ['key' => 'user_management', 'label' => 'User Management', 'category' => 'access', 'dependencies' => ['role_permissions'], 'default_enabled' => true],
            ['key' => 'program_management', 'label' => 'University Programs Management', 'category' => 'academics', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'moodle_lms', 'label' => 'Moodle LMS Integration', 'category' => 'integrations', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'moodle_sso', 'label' => 'Moodle SSO', 'category' => 'integrations', 'dependencies' => ['moodle_lms'], 'default_enabled' => true],
            ['key' => 'course_sync', 'label' => 'Course Sync Management', 'category' => 'integrations', 'dependencies' => ['moodle_lms'], 'default_enabled' => true],
            // Also inserted by migration 2026_10_09_000001 (deploys don't run this seeder). Server-side gate in MoodleCategoryAutoMapService.
            ['key' => 'moodle_category_automap', 'label' => 'Moodle Category Auto-Map', 'category' => 'integrations', 'dependencies' => ['moodle_lms'], 'default_enabled' => false],
            ['key' => 'hostel_management', 'label' => 'Hostel Management', 'category' => 'housing', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'grading', 'label' => 'Grading and GPA', 'category' => 'academics', 'dependencies' => ['program_management'], 'default_enabled' => true],
            ['key' => 'clearance', 'label' => 'Clearance System', 'category' => 'operations', 'dependencies' => ['user_management'], 'default_enabled' => true],
            ['key' => 'session_semester', 'label' => 'Session and Semester Management', 'category' => 'academics', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'gamification', 'label' => 'Gamification and Leaderboard', 'category' => 'engagement', 'dependencies' => ['moodle_lms'], 'default_enabled' => false],
            ['key' => 'notifications', 'label' => 'Notifications', 'category' => 'communication', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'calendar_timetable_sync', 'label' => 'Calendar and Timetable Sync', 'category' => 'integrations', 'dependencies' => ['moodle_lms', 'session_semester'], 'default_enabled' => true],
            ['key' => 'profile_settings', 'label' => 'Profile Settings', 'category' => 'core', 'dependencies' => ['registration'], 'default_enabled' => true],
            ['key' => 'analytics', 'label' => 'Analytics', 'category' => 'insights', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'audit', 'label' => 'Audit System', 'category' => 'operations', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'system_configuration', 'label' => 'System Configuration', 'category' => 'operations', 'dependencies' => [], 'default_enabled' => true],
            ['key' => 'portal_settings', 'label' => 'Portal Settings', 'category' => 'operations', 'dependencies' => ['system_configuration'], 'default_enabled' => true],
        ];
    }
}
