<?php

namespace App\Modules\Notification\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Notification\Notification;
use App\Models\User;
use App\Modules\Notification\Requests\BulkNotificationRequest;
use App\Modules\Notification\Requests\ListNotificationsRequest;
use App\Modules\Notification\Requests\SendNotificationRequest;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NotificationController extends Controller
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    public function index(ListNotificationsRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $payload = $request->validated();

        $query = Notification::query()->where('user_id', $user->id);

        foreach (['status' => 'status', 'channel' => 'channel'] as $input => $column) {
            if (! empty($payload[$input])) {
                $query->where($column, $payload[$input]);
            }
        }

        $paginator = $query->orderByDesc('id')->paginate($payload['limit'] ?? 15);
        $unreadCount = Notification::query()->where('user_id', $user->id)->where('channel', 'IN_APP')->where('status', '!=', 'READ')->count();

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Notification $n) => $this->serialize($n))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'unreadCount' => $unreadCount],
        ]);
    }

    public function show(Request $request, Notification $notification): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        abort_unless($notification->user_id === $user->id, Response::HTTP_FORBIDDEN, 'You are not allowed to view this notification.');

        return response()->json(['data' => $this->serialize($notification)]);
    }

    /** In-app only (2026-11-19): email/SMS copies are never "read" here and kept the badge from going down. */
    public function unreadCount(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $count = Notification::query()->where('user_id', $user->id)->where('channel', 'IN_APP')->where('status', '!=', 'READ')->count();

        return response()->json(['data' => ['unreadCount' => $count]]);
    }

    public function store(SendNotificationRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $notification = $this->notifications->send($request->validated(), $admin);

        return response()->json(['data' => $this->serialize($notification)], Response::HTTP_CREATED);
    }

    public function bulkStore(BulkNotificationRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $result = $this->notifications->sendBulk($payload['userIds'], $payload, $admin);

        return response()->json(['data' => $result], Response::HTTP_CREATED);
    }

    public function markRead(Request $request, Notification $notification): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        abort_unless($notification->user_id === $user->id, Response::HTTP_FORBIDDEN, 'You are not allowed to modify this notification.');

        $updated = $this->notifications->markRead($notification);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $this->notifications->markAllRead($user->id);

        return response()->json(['data' => ['status' => 'READ']]);
    }

    private function serialize(Notification $n): array
    {
        return [
            'id' => $n->id,
            'subject' => $n->subject,
            'body' => $n->body,
            'channel' => $n->channel,
            'status' => $n->status,
            'sentAt' => optional($n->sent_at)?->toISOString(),
            'readAt' => optional($n->read_at)?->toISOString(),
            'createdAt' => optional($n->created_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
