<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * UserModuleService::sendOnboardingEmail() looks this template up by name
 * for every staff/lecturer invite (create + resend-invite). Nothing ever
 * created it, so invites failed with "No welcome email template configured"
 * before the mailer (Resend) was even called.
 *
 * Insert-only: if an admin already created/edited "tutor_welcome_email"
 * via POST /notifications/templates, their version is left untouched.
 * Body is plain text because NotificationService::deliverEmail() sends it
 * with Mail::raw(). {{placeholders}} are filled by
 * NotificationService::interpolate().
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('notification_templates')->where('name', 'tutor_welcome_email')->exists();

        if ($exists) {
            return;
        }

        DB::table('notification_templates')->insert([
            'name' => 'tutor_welcome_email',
            'subject' => 'Your odlesut account has been created',
            'body' => implode("\n", [
                'Hello {{firstName}},',
                '',
                'An account has been created for you on odl.esut.',
                '',
                'Email: {{email}}',
                'Temporary password: {{tempPassword}}',
                '',
                'Sign in here: {{loginUrl}}',
                '',
                'You will be asked to change this password after your first login.',
                'If you were not expecting this email, please ignore it.',
                '',
                'odlesut',
            ]),
            'channel' => 'EMAIL',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('notification_templates')->where('name', 'tutor_welcome_email')->delete();
    }
};
