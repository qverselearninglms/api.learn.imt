<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Invitation model (2026-11-12): invited people no longer get a temporary
 * password. The welcome email carries a single-use link to set their own
 * password, after which they sign in with their email and that password.
 *
 * The old body printed {{tempPassword}}, which is no longer filled in, so a
 * template still containing it is replaced. A template an admin has already
 * rewritten without it is left alone.
 */
return new class extends Migration
{
    private const BODY = [
        'Hello {{firstName}},',
        '',
        'An account has been created for you on the ESUT Open and Distance Learning (ODL) portal.',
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
        'ESUT ODL',
    ];

    public function up(): void
    {
        $row = DB::table('notification_templates')->where('name', 'tutor_welcome_email')->first();
        $values = [
            'subject' => 'Set up your ESUT ODL portal account',
            'body' => implode("\n", self::BODY),
            'updated_at' => now(),
        ];

        if ($row === null) {
            DB::table('notification_templates')->insert($values + [
                'name' => 'tutor_welcome_email',
                'channel' => 'EMAIL',
                'is_active' => true,
                'created_at' => now(),
            ]);

            return;
        }

        if (str_contains((string) $row->body, '{{tempPassword}}')) {
            DB::table('notification_templates')->where('id', $row->id)->update($values);
        }
    }

    public function down(): void
    {
        // Not restored: the temporary-password email no longer matches how invitations work.
    }
};
