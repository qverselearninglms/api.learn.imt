<?php

namespace App\Console\Commands;

use App\Models\Notification\NotificationTemplate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Why didn't the invite email go out? Shows the mail settings the app is
 * REALLY using (after config:cache - edits to .env are ignored until the
 * cache is rebuilt), checks the welcome template, the latest failed email
 * notifications, and sends one real test email with the exact error.
 *
 *   php artisan mail:check you@example.com
 */
class MailCheckCommand extends Command
{
    protected $signature = 'mail:check {to? : Send a test email to this address}';

    protected $description = 'Show the live mail configuration, recent email failures, and send a test email';

    public function handle(): int
    {
        $mailer = (string) config('mail.default');
        $from = (string) config('mail.from.address');
        $key = (string) (config('resend.api_key') ?? config('services.resend.key') ?? '');
        $problems = [];

        $this->line('Config cached: ' . (app()->configurationIsCached() ? 'YES - after editing .env run `php artisan config:cache` again' : 'no'));
        $this->line("MAIL_MAILER: $mailer");
        $this->line('MAIL_FROM_ADDRESS: ' . ($from !== '' ? $from : '(empty)'));
        $this->line('MAIL_FROM_NAME: ' . config('mail.from.name'));

        if ($mailer === 'resend') {
            $this->line('RESEND_API_KEY: ' . ($key === '' ? '(empty)' : 'set, ' . strlen($key) . ' characters, starts "' . substr($key, 0, 3) . '"'));
            if ($key === '') {
                $problems[] = 'RESEND_API_KEY is empty in the running config.';
            } elseif (! str_starts_with($key, 're_')) {
                $problems[] = 'RESEND_API_KEY does not start with "re_" - check it was copied whole.';
            }
            if ($key !== '') {
                $sender = app(\App\Support\Mail\ResendSenderDomain::class);
                $sender->forget();
                $verified = $sender->verifiedDomains();
                $this->line('Resend verified domains: ' . ($verified === [] ? '(could not list - key may be "sending access" only; set MAIL_VERIFIED_DOMAIN)' : implode(', ', $verified)));
                $this->line('Emails will actually be sent from: ' . $sender->resolve($from));
            }
        } elseif (in_array($mailer, ['log', 'array'], true)) {
            $problems[] = "MAIL_MAILER is \"$mailer\": emails are written to the log, never sent. Set MAIL_MAILER=resend.";
        } elseif ($mailer === 'smtp' && ! config('mail.mailers.smtp.host')) {
            $problems[] = 'MAIL_MAILER is smtp (the default when MAIL_MAILER is empty) with no MAIL_HOST. Set MAIL_MAILER=resend.';
        }
        if ($from === '') {
            $problems[] = 'MAIL_FROM_ADDRESS is not set to an address on your Resend-verified domain.';
        }

        $template = NotificationTemplate::query()->where('name', 'tutor_welcome_email')->first();
        $this->line('Welcome template (tutor_welcome_email): ' . ($template ? "present (id {$template->id})" : 'MISSING'));
        if ($template === null) {
            $problems[] = 'The welcome email template is missing - run `php artisan migrate --force` (it is seeded by a migration).';
        }

        $failed = DB::table('notifications')->where('channel', 'EMAIL')->where('status', 'FAILED')->orderByDesc('id')->limit(5)->get(['id', 'created_at', 'failure_reason']);
        if ($failed->isNotEmpty()) {
            $this->newLine();
            $this->line('Latest failed emails:');
            foreach ($failed as $f) {
                $this->line("  #{$f->id} {$f->created_at}: " . mb_substr((string) $f->failure_reason, 0, 300));
            }
        }

        foreach ($problems as $p) {
            $this->error($p);
        }

        $to = $this->argument('to');
        if ($to === null) {
            $this->newLine();
            $this->line('Add an address to send a test: php artisan mail:check you@example.com');

            return $problems === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        try {
            Mail::raw(
                "Dear Clinton,\n\nWe have received your application for admission to IMT Digital Orientation Program.\n\nApplication number: IMT-PREVIEW-00001\nProgramme: Digital Orientation\n\nYour application is now being reviewed. We will contact you by email if anything is missing. You can follow its progress by signing in to the portal at " . rtrim((string) config('app.frontend_url', config('app.url')), '/') . ".\n\nRegards,\nAdmissions, IMT Digital Orientation Program\n\nThis is a preview email sent by php artisan mail:check.",
                function ($m) use ($to) {
                    $m->to($to)->subject('Application received: IMT-PREVIEW-00001');
                },
            );
            $this->info("Test email accepted by \"$mailer\" for $to. Check the inbox (and spam).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Sending failed: ' . $e->getMessage());
            if (str_contains(strtolower($e->getMessage()), 'domain')) {
                $this->line('Hint: the MAIL_FROM_ADDRESS domain must be verified in the Resend dashboard (Domains).');
            }

            return self::FAILURE;
        }
    }
}
