<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach ([
            ['title' => 'Finding your course materials', 'body' => 'Open My Courses, choose your registered course, then open its Materials area. If a file is missing, ask your tutor or use Ask a human.'],
            ['title' => 'Using recorded lectures', 'body' => 'Open the relevant course and choose its recorded lecture. Check course announcements if a recording or transcript is not available.'],
            ['title' => 'Joining a live lecture', 'body' => 'Open your timetable or course page and use the meeting link shown for that class. If the link is missing, contact your tutor.'],
            ['title' => 'Attempting a quiz', 'body' => 'Open the course in Moodle, select the quiz, read its opening and closing times, then choose Attempt quiz. Contact your tutor if the attempt button is unavailable.'],
            ['title' => 'Checking course registration', 'body' => 'Open Course Registration from your student dashboard and review the current session status. Ask Student Support if a course or registration status looks wrong.'],
            ['title' => 'Checking fees and payments', 'body' => 'Open Fees from your student dashboard to review invoices and payment status. Never send passwords, card details, or payment references in chat.'],
            ['title' => 'Checking results', 'body' => 'Open Results from your student dashboard. Results appear when they have been published. Contact your department if a published result is missing.'],
            ['title' => 'Checking examination clearance', 'body' => 'Open Examination Clearance from your student dashboard and follow any listed steps. Contact the relevant office if the page shows an error.'],
            ['title' => 'Resetting your password', 'body' => 'Use Forgot password on the portal sign-in page and follow instructions sent to your registered email address. Never share your password with support staff.'],
            ['title' => 'Signing in to Moodle', 'body' => 'Open Moodle from the portal course link and sign in with your institution account. If access fails, use Ask a human. Never include your password.'],
            ['title' => 'Getting human support', 'body' => 'Choose Ask a human in the help assistant or open Student Problems from your dashboard. Include a short issue description and the page where it happened.'],
        ] as $article) {
            DB::table('ai_kb_articles')->updateOrInsert(['title' => $article['title']], $article + [
                'tags' => json_encode([], JSON_THROW_ON_ERROR), 'audience' => 'STUDENT', 'is_published' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Help articles are editable by admins after seeding; preserve those edits on rollback.
    }
};
