<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicUnit;
use App\Models\Academic\Level;
use App\Models\User;
use App\Modules\Academic\Requests\CreateLevelRequest;
use App\Modules\Academic\Requests\UpdateLevelRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LevelController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);
        $levels = Level::query()->orderBy('numeric_value')->get();

        return response()->json(['data' => $levels->map(fn(Level $l) => $this->serialize($l))->values()->all()]);
    }

    public function store(CreateLevelRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $level = Level::query()->create([
            'name' => $payload['name'],
            'numeric_value' => $payload['numericValue'],
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Level', 'entityId' => $level->id, 'newValues' => $payload]);
        Log::info('Level created', ['levelId' => $level->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($level)], Response::HTTP_CREATED);
    }

    /**
     * Rename a level and/or change its number. Records point at the level by id,
     * so they follow it automatically; the number is still meaningful elsewhere
     * (promotion's "next level" is the next higher number; invoice filters and the
     * legacy migration look levels up by number), which the portal warns about.
     * Structure-tree nodes that mirror this level and still carry its old name are
     * renamed with it. Nothing is changed on the LMS.
     */
    public function update(UpdateLevelRequest $request, Level $level): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = ['name' => $level->name, 'numericValue' => $level->numeric_value];

        $updates = [];
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('numericValue', $payload)) {
            $updates['numeric_value'] = $payload['numericValue'];
        }

        DB::transaction(function () use ($level, $updates, $old) {
            $level->update($updates);
            if (isset($updates['name']) && $updates['name'] !== $old['name']) {
                AcademicUnit::query()
                    ->where('level_id', $level->id)
                    ->where('name', $old['name'])
                    ->update(['name' => $updates['name']]);
            }
        });

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Level', 'entityId' => $level->id, 'oldValues' => $old, 'newValues' => $payload]);
        Log::info('Level updated', ['levelId' => $level->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($level->fresh())]);
    }

    private function serialize(Level $l): array
    {
        return [
            'id' => $l->id,
            'name' => $l->name,
            'numericValue' => $l->numeric_value,
            'createdAt' => optional($l->created_at)?->toISOString(),
            'updatedAt' => optional($l->updated_at)?->toISOString(),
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
