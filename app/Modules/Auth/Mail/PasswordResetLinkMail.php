<?php

namespace App\Modules\Auth\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

/** The "forgot password" email (2026-12-03): a link to set a new password. */
class PasswordResetLinkMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $name,
        public readonly string $url,
        public readonly int $validHours,
    ) {}

    public function build(): self
    {
        $institution = e((string) config('app.name', 'the portal'));
        $name = e($this->name !== '' ? $this->name : 'there');
        $url = e($this->url);
        $hours = $this->validHours === 1 ? '1 hour' : "{$this->validHours} hours";

        return $this->subject('Reset your password')->html(<<<HTML
<p>Hello {$name},</p>
<p>We received a request to reset the password for your {$institution} account.</p>
<p><a href="{$url}" style="display:inline-block;padding:10px 18px;background:#7a1f1f;color:#ffffff;text-decoration:none;border-radius:6px">Set a new password</a></p>
<p>Or copy this link into your browser:<br><a href="{$url}">{$url}</a></p>
<p>The link works once and expires in {$hours}. If you didn't ask for this, ignore this email: your password stays the same.</p>
HTML);
    }
}
