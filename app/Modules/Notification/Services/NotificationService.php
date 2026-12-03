<?php

namespace App\Modules\Notification\Services;

use App\Models\Notification\Notification;
use App\Models\Notification\NotificationTemplate;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * notification_workflow.md. No Bull/Redis queue infrastructure exists in
 * this environment (see PROJECT_TRACKER.md) — delivery is attempted inline
 * at send time instead of queued, and IN_APP always succeeds synchronously
 * per the workflow's own "no queue needed" branch. EMAIL has no mail
 * transport configured; SMS/PUSH have no provider at all — both fail over
 * to FAILED with a clear error rather than pretending to deliver.
 */
class NotificationService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function send(array $payload, User $actor): Notification
    {
        [$subject, $body] = $this->resolveContent($payload);

        $notification = Notification::query()->create([
            'user_id' => $payload['userId'],
            'template_id' => $payload['templateId'] ?? null,
            'subject' => $subject,
            'body' => $body,
            'channel' => $payload['channel'],
            'status' => 'PENDING',
            'created_at' => now(),
        ]);

        $this->deliver($notification);

        $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'Notification', 'entityId' => $notification->id, 'newValues' => ['recipientUserId' => $payload['userId'], 'channel' => $payload['channel']]]);
        Log::info('Notification sent', ['notificationId' => $notification->id, 'userId' => $payload['userId'], 'channel' => $payload['channel'], 'status' => $notification->status]);

        return $notification->fresh();
    }

    /**
     * @param array<int, int> $userIds
     * @return array{sent: int, errors: array<int, array{userId: int, message: string}>}
     */
    public function sendBulk(array $userIds, array $payload, User $actor): array
    {
        $sent = 0;
        $errors = [];

        foreach ($userIds as $userId) {
            try {
                $this->send(array_merge($payload, ['userId' => $userId]), $actor);
                $sent++;
            } catch (Throwable $e) {
                $errors[] = ['userId' => $userId, 'message' => $e->getMessage()];
            }
        }

        Log::info('Bulk notification dispatch complete', ['sent' => $sent, 'errors' => count($errors)]);

        return ['sent' => $sent, 'errors' => $errors];
    }

    public function markRead(Notification $notification): Notification
    {
        abort_if($notification->status === 'READ', Response::HTTP_BAD_REQUEST, 'Notification is already read.');

        $notification->update(['status' => 'READ', 'read_at' => now()]);

        return $notification->fresh();
    }

    public function markAllRead(int $userId): int
    {
        return Notification::query()->where('user_id', $userId)->where('status', '!=', 'READ')->update(['status' => 'READ', 'read_at' => now()]);
    }

    /**
     * @return array{string, string}
     */
    private function resolveContent(array $payload): array
    {
        $subject = $payload['subject'];
        $body = $payload['body'];

        if (! empty($payload['templateId'])) {
            $template = NotificationTemplate::query()->find($payload['templateId']);

            if ($template !== null) {
                $user = User::query()->find($payload['userId']);
                $variables = array_merge([
                    'firstName' => $user?->first_name,
                    'lastName' => $user?->last_name,
                    'email' => $user?->email,
                ], $payload['variables'] ?? []);

                $subject = $subject ?: $this->interpolate($template->subject, $variables);
                $body = $body ?: $this->interpolate($template->body, $variables);
            }
        }

        return [$subject, $body];
    }

    private function interpolate(string $text, array $variables): string
    {
        foreach ($variables as $key => $value) {
            $text = str_replace('{{' . $key . '}}', (string) ($value ?? ''), $text);
        }

        return $text;
    }

    private function deliver(Notification $notification): void
    {
        if ($notification->channel === 'IN_APP') {
            $notification->update(['status' => 'SENT', 'sent_at' => now()]);

            return;
        }

        try {
            match ($notification->channel) {
                'EMAIL' => $this->deliverEmail($notification),
                'SMS' => $this->deliverSms($notification),
                'PUSH' => $this->deliverPush($notification),
                default => null,
            };
            $notification->update(['status' => 'SENT', 'sent_at' => now()]);
        } catch (Throwable $e) {
            $notification->update(['status' => 'FAILED', 'failure_reason' => $e->getMessage()]);
            Log::warning('Notification delivery failed', ['notificationId' => $notification->id, 'channel' => $notification->channel, 'error' => $e->getMessage()]);
            // An email that cannot be sent is a problem the super admins must
            // see (mail settings, provider down), not just a log line.
            if ($notification->channel === 'EMAIL') {
                app(\App\Modules\Audit\Services\StaffAlertService::class)->alert(
                    'email-failed|' . get_class($e) . '|' . mb_substr($e->getMessage(), 0, 120),
                    'Email could not be sent',
                    "An email (\"{$notification->subject}\") to user #{$notification->user_id} could not be sent.\nError: " . mb_substr($e->getMessage(), 0, 500) . "\nOther emails are probably failing the same way. Check the mail settings (php artisan mail:check).",
                    ['super_admin'],
                );
            }
        }
    }

    private function deliverEmail(Notification $notification): void
    {
        $user = User::query()->findOrFail($notification->user_id);
        Mail::raw($notification->body, function ($message) use ($user, $notification) {
            $message->to($user->email)->subject($notification->subject);
        });
    }

    /**
     * No SMS provider is configured in this environment — always fails over
     * to FAILED rather than pretending to deliver.
     */
    private function deliverSms(Notification $notification): void
    {
        $user = User::query()->findOrFail($notification->user_id);
        abort_if(empty($user->phone_number), Response::HTTP_BAD_REQUEST, 'User has no phone number on file.');

        throw new \RuntimeException('No SMS provider is configured (see settings group "notification" / SmsService — not built in this environment).');
    }

    /**
     * No push provider is configured in this environment — same treatment as SMS.
     */
    private function deliverPush(Notification $notification): void
    {
        throw new \RuntimeException('No push notification provider is configured in this environment.');
    }
}
