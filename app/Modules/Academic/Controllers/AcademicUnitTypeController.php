<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicUnitType;
use App\Models\User;
use App\Modules\Academic\Requests\CreateAcademicUnitTypeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** api-v2.md §"Academic Structure" — /academic-structure/unit-types, Admin only. */
class AcademicUnitTypeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $types = AcademicUnitType::query()->orderBy('id')->get();

        return response()->json(['data' => $types->map(fn (AcademicUnitType $t) => $this->serialize($t))->values()->all()]);
    }

    public function store(CreateAcademicUnitTypeRequest $request): JsonResponse
    {
        $this->requireAdmin($request);
        $payload = $request->validated();

        $type = AcademicUnitType::query()->create(['code' => $payload['code'], 'label' => $payload['label']]);

        return response()->json(['data' => $this->serialize($type)], Response::HTTP_CREATED);
    }

    private function serialize(AcademicUnitType $t): array
    {
        return ['id' => $t->id, 'code' => $t->code, 'label' => $t->label];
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
