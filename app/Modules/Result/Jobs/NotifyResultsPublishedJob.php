<?php

namespace App\Modules\Result\Jobs;

use App\Models\Academic\Semester;
use App\Models\Notification\NotificationTemplate;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Results ready" IN_APP + EMAIL notice. Deliberately carries no grades (sensitive
 * academic data should not travel by plain email) — a heads-up to log in.
 */
class NotifyResultsPublishedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @param list<int> $studentIds */
    public function __construct(public readonly int $semesterId, public readonly array $studentIds, public readonly int $actorId, public readonly bool $amended = false)
    {
    }

    public function handle(NotificationService $notification): void
    {
        try {
            $actor = User::query()->findOrFail($this->actorId);
            $userIds = Student::query()->whereIn('id', $this->studentIds)->pluck('user_id')->unique()->values()->all();
            if ($userIds === []) {
                return;
            }

            $semesterName = Semester::query()->find($this->semesterId)?->name ?? "semester #{$this->semesterId}";
            $verb = $this->amended ? 'have been updated' : 'have been published';

            $notification->sendBulk($userIds, ['channel' => 'IN_APP', 'subject' => $this->amended ? 'Result updated' : 'Grades published', 'body' => "Your grades for {$semesterName} {$verb}."], $actor);

            $templateId = NotificationTemplate::query()->where('name', 'results_published_email')->value('id');
            [$subject, $body] = $templateId !== null ? ['', ''] : [
                $this->amended ? 'Your Result Has Been Updated' : 'Your Results Have Been Published',
                "Your grades for {$semesterName} {$verb}. Log in to your portal account to view your results.",
            ];
            $notification->sendBulk($userIds, ['channel' => 'EMAIL', 'templateId' => $templateId, 'subject' => $subject, 'body' => $body, 'variables' => ['semesterName' => $semesterName]], $actor);
        } catch (Throwable $e) {
            Log::warning('Failed to notify students of grade publication', ['semesterId' => $this->semesterId, 'error' => $e->getMessage()]);
        }
    }
}
