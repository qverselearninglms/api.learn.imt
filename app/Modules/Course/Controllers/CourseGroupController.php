<?php

namespace App\Modules\Course\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Course\CourseGroup;
use App\Models\User;
use App\Modules\Course\Requests\CreateCourseGroupRequest;
use App\Modules\Course\Requests\SetCourseGroupCategoryRequest;
use App\Modules\Course\Requests\UpdateCourseGroupRequest;
use App\Modules\Course\Services\CourseGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Course groups (2026-11-28), admin and super admin: General Studies,
 * Digital Orientation and other courses every programme takes, from their
 * own Moodle categories (CourseGroupService).
 */
class CourseGroupController extends Controller
{
    public function __construct(private readonly CourseGroupService $groups) {}

    /** GET /courses/groups → { groups, candidates } */
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $this->groups->overview()]);
    }

    /** POST /courses/groups { moodleCategoryId, name, code, requiredForDirectEntry, majorProgramId? } */
    public function store(CreateCourseGroupRequest $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        $d = $request->validated();
        $group = $this->groups->create((int) $d['moodleCategoryId'], $d['name'], $d['code'], (bool) ($d['requiredForDirectEntry'] ?? false),
            isset($d['majorProgramId']) ? (int) $d['majorProgramId'] : null, $actor);

        return response()->json(['data' => ['id' => $group->id]], Response::HTTP_CREATED);
    }

    /** PATCH /courses/groups/{id} { name?, code?, requiredForDirectEntry?, isActive? } */
    public function update(UpdateCourseGroupRequest $request, int $id): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        $this->groups->update(CourseGroup::query()->findOrFail($id), $request->validated(), $actor);

        return response()->json(['data' => ['id' => $id]]);
    }

    /** PUT /courses/groups/{id}/categories/{moodleCategoryId} { levelId, termNumber } */
    public function setCategory(SetCourseGroupCategoryRequest $request, int $id, int $moodleCategoryId): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        $d = $request->validated();
        $c = $this->groups->setCategory(CourseGroup::query()->findOrFail($id), $moodleCategoryId,
            isset($d['levelId']) ? (int) $d['levelId'] : null, isset($d['termNumber']) ? (int) $d['termNumber'] : null, $actor);

        return response()->json(['data' => ['moodleCategoryId' => $c->moodle_category_id, 'levelId' => $c->level_id, 'termNumber' => $c->term_number]]);
    }

    /** POST /courses/groups/{id}/sync → what was made and what needs attention */
    public function sync(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireAdmin($request);

        return response()->json(['data' => $this->groups->sync(CourseGroup::query()->findOrFail($id), $actor)]);
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
