<?php

namespace App\Modules\Content\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Content\Announcement;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Content\Requests\CreateAnnouncementRequest;
use App\Modules\Content\Requests\UpdateAnnouncementRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AnnouncementController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Announcement::query()
            ->where('is_published', true)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });

        if ($request->filled('category')) {
            $query->where('category', $request->string('category'));
        }
        if ($request->filled('priority')) {
            $query->where('priority', $request->string('priority'));
        }

        $perPage = min(max((int) $request->integer('limit', 15), 1), 100);
        $paginator = $query
            ->orderByRaw("FIELD(priority, 'urgent', 'high', 'normal', 'low')")
            ->orderByDesc('published_at')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Announcement $a) => $this->serialize($a))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function all(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        $perPage = min(max((int) $request->integer('limit', 15), 1), 100);
        $paginator = Announcement::query()->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Announcement $a) => $this->serialize($a))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function show(Request $request, Announcement $announcement): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->serialize($announcement)]);
    }

    public function store(CreateAnnouncementRequest $request): JsonResponse
    {
        $author = $this->requireStaff($request);
        $payload = $request->validated();
        $isPublished = $payload['isPublished'] ?? false;

        $announcement = Announcement::query()->create([
            'title' => $payload['title'],
            'content' => $payload['content'],
            'category' => $payload['category'],
            'priority' => $payload['priority'] ?? 'normal',
            'published_by' => $author->id,
            'published_at' => $isPublished ? now() : null,
            'expires_at' => $payload['expiresAt'] ?? null,
            'is_published' => $isPublished,
        ]);

        $this->audit->log(['userId' => $author->id, 'action' => 'CREATE', 'entityType' => 'Announcement', 'entityId' => $announcement->id, 'newValues' => $announcement->only(['title', 'content', 'category', 'priority', 'is_published', 'published_at', 'expires_at'])]);

        return response()->json($this->serialize($announcement), Response::HTTP_CREATED);
    }

    public function update(UpdateAnnouncementRequest $request, Announcement $announcement): JsonResponse
    {
        $user = $this->requireAuthorOrAdmin($request, $announcement);
        $payload = $request->validated();
        $old = $announcement->only(['title', 'content', 'category', 'priority', 'expires_at']);

        $updates = [];
        foreach (['title' => 'title', 'content' => 'content', 'category' => 'category', 'priority' => 'priority', 'expiresAt' => 'expires_at'] as $key => $column) {
            if (array_key_exists($key, $payload)) {
                $updates[$column] = $payload[$key];
            }
        }

        $announcement->update($updates);

        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'Announcement', 'entityId' => $announcement->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json($this->serialize($announcement->fresh()));
    }

    public function destroy(Request $request, Announcement $announcement): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = $announcement->only(['title', 'content', 'category', 'priority', 'is_published', 'published_at', 'expires_at']);
        $announcement->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Announcement', 'entityId' => $announcement->id, 'oldValues' => $old]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    public function publish(Request $request, Announcement $announcement): JsonResponse
    {
        $user = $this->requireAuthorOrAdmin($request, $announcement);
        $old = ['isPublished' => $announcement->is_published, 'publishedAt' => optional($announcement->published_at)?->toISOString()];
        $announcement->update(['is_published' => true, 'published_at' => now()]);

        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'Announcement', 'entityId' => $announcement->id, 'oldValues' => $old, 'newValues' => ['isPublished' => true, 'publishedAt' => optional($announcement->fresh()->published_at)?->toISOString()]]);

        return response()->json([
            'id' => $announcement->id,
            'isPublished' => true,
            'publishedAt' => optional($announcement->fresh()->published_at)?->toISOString(),
        ]);
    }

    public function unpublish(Request $request, Announcement $announcement): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = ['isPublished' => $announcement->is_published];
        $announcement->update(['is_published' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Announcement', 'entityId' => $announcement->id, 'oldValues' => $old, 'newValues' => ['isPublished' => false]]);

        return response()->json($this->serialize($announcement->fresh()));
    }

    private function serialize(Announcement $a): array
    {
        return [
            'id' => $a->id,
            'title' => $a->title,
            'content' => $a->content,
            'category' => $a->category,
            'priority' => $a->priority,
            'publishedBy' => $a->published_by,
            'isPublished' => $a->is_published,
            'publishedAt' => optional($a->published_at)?->toISOString(),
            'expiresAt' => optional($a->expires_at)?->toISOString(),
            'createdAt' => optional($a->created_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireAuthorOrAdmin(Request $request, Announcement $announcement): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless(
            $user->hasAnyRole('admin') || ($user->hasAnyRole('staff') && $announcement->published_by === $user->id),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to perform this action.'
        );

        return $user;
    }
}
