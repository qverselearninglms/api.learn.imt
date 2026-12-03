<?php

namespace App\Modules\Notification\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Notification\NotificationTemplate;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Notification\Requests\CreateTemplateRequest;
use App\Modules\Notification\Requests\UpdateTemplateRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TemplateController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $templates = NotificationTemplate::query()->orderBy('name')->get();

        return response()->json(['data' => $templates->map(fn(NotificationTemplate $t) => $this->serialize($t))->values()->all()]);
    }

    public function show(Request $request, NotificationTemplate $template): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $this->serialize($template)]);
    }

    public function store(CreateTemplateRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $template = NotificationTemplate::query()->create([
            'name' => $payload['name'],
            'subject' => $payload['subject'],
            'body' => $payload['body'],
            'channel' => $payload['channel'],
            'is_active' => true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'NotificationTemplate', 'entityId' => $template->id, 'newValues' => $template->only(['name', 'subject', 'body', 'channel', 'is_active'])]);

        return response()->json(['data' => $this->serialize($template)], Response::HTTP_CREATED);
    }

    public function update(UpdateTemplateRequest $request, NotificationTemplate $template): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $template->only(['name', 'subject', 'body', 'channel']);

        $template->update(array_filter([
            'name' => $payload['name'] ?? null,
            'subject' => $payload['subject'] ?? null,
            'body' => $payload['body'] ?? null,
            'channel' => $payload['channel'] ?? null,
        ], static fn ($v) => $v !== null));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'NotificationTemplate', 'entityId' => $template->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json(['data' => $this->serialize($template->fresh())]);
    }

    public function destroy(Request $request, NotificationTemplate $template): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = ['isActive' => $template->is_active];
        $template->update(['is_active' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'DEACTIVATE', 'entityType' => 'NotificationTemplate', 'entityId' => $template->id, 'oldValues' => $old, 'newValues' => ['isActive' => false]]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(NotificationTemplate $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'subject' => $t->subject,
            'body' => $t->body,
            'channel' => $t->channel,
            'isActive' => $t->is_active,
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
