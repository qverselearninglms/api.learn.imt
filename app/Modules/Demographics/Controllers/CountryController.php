<?php

namespace App\Modules\Demographics\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Demographics\Country;
use App\Models\User;
use App\Modules\Demographics\Requests\CreateCountryRequest;
use App\Modules\Demographics\Requests\UpdateCountryRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class CountryController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = Country::query();
        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->string('search') . '%');
        }
        if ($request->has('isActive')) {
            $query->where('is_active', $request->boolean('isActive'));
        }

        return response()->json(['data' => $query->orderBy('name')->get()->map(fn(Country $c) => $this->serialize($c))->values()->all()]);
    }

    public function show(Request $request, Country $country): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->serialize($country)]);
    }

    public function store(CreateCountryRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $country = Country::query()->create([
            'name' => $payload['name'],
            'code' => isset($payload['code']) ? strtoupper($payload['code']) : null,
            'is_active' => $payload['isActive'] ?? true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Country', 'entityId' => $country->id, 'newValues' => $payload]);
        Log::info('Country created', ['countryId' => $country->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($country)], Response::HTTP_CREATED);
    }

    public function update(UpdateCountryRequest $request, Country $country): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $country->only(['name', 'code', 'is_active']);

        $updates = [];
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('code', $payload)) {
            $updates['code'] = $payload['code'] !== null ? strtoupper($payload['code']) : null;
        }
        if (array_key_exists('isActive', $payload)) {
            $updates['is_active'] = $payload['isActive'];
        }

        $country->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Country', 'entityId' => $country->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json(['data' => $this->serialize($country->fresh())]);
    }

    /**
     * demographics_workflow.md §3 — 400 if the country has any State rows,
     * a hard delete otherwise (not the is_active soft-toggle Faculty/
     * Department use elsewhere in this codebase — see workflow doc for why
     * this module's delete is deliberately real).
     */
    public function destroy(Request $request, Country $country): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        $statesCount = $country->states()->count();
        abort_if($statesCount > 0, Response::HTTP_BAD_REQUEST, "Cannot delete — {$statesCount} state(s) still reference this country.");

        $old = $this->serialize($country);
        $country->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Country', 'entityId' => $country->id, 'oldValues' => $old]);
        Log::info('Country deleted', ['countryId' => $country->id, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(Country $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'code' => $c->code,
            'isActive' => $c->is_active,
            'createdAt' => optional($c->created_at)?->toISOString(),
            'updatedAt' => optional($c->updated_at)?->toISOString(),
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
