<?php

namespace App\Modules\Notification\Support;

use Illuminate\Support\Facades\DB;

/**
 * The invitation ("welcome") email every new staff member, tutor or
 * admin-created account gets: a single-use link to set their own password.
 *
 * One definition used everywhere it is needed, so the email can never be
 * "not configured": UserModuleService::sendOnboardingEmail() calls ensure()
 * before sending, and Instance Reset re-seeds it (InstanceDefaultsSeeder),
 * because a factory reset empties notification_templates (found live
 * 2026-11-12: invites failed with "No welcome email template configured").
 *
 * An admin may edit the stored template; ensure() never overwrites an
 * existing row, it only creates one when none exists.
 */
final class WelcomeEmailTemplate
{
    public const NAME = 'tutor_welcome_email';

    public const SUBJECT = 'Set up your IMT Digital Orientation Program account';

    public const BODY = [
        'Hello {{firstName}},',
        '',
        'An account has been created for you on the Institute of Management and Technology portal.',
        '',
        'To get started, set your password using this link:',
        '{{setPasswordUrl}}',
        '',
        'The link can be used once and expires in {{expiresInDays}} days.',
        '',
        'After setting your password, sign in at {{loginUrl}} with your email address ({{email}}) and your new password.',
        '',
        'If you were not expecting this email, you can safely ignore it.',
        '',
        'Regards,',
        'IMT Digital Orientation Program',
    ];

    /** Id of the welcome template, creating it first if it does not exist. */
    public static function ensure(): int
    {
        $id = DB::table('notification_templates')->where('name', self::NAME)->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('notification_templates')->insertGetId([
            'name' => self::NAME,
            'subject' => self::SUBJECT,
            'body' => implode("\n", self::BODY),
            'channel' => 'EMAIL',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
