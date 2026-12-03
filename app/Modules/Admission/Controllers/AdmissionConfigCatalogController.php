<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admission\Services\OptionsSourceResolver;
use App\Modules\Admission\Services\StageTypeCatalog;
use App\Modules\Admission\Services\SystemFieldCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Dynamic Admission, API_CONTRACTS.md §1 — read-only reference catalogs. */
class AdmissionConfigCatalogController extends Controller
{
    public function __construct(private readonly OptionsSourceResolver $optionsSources)
    {
    }

    /** GET /admissions/config/system-fields — admin. */
    public function systemFields(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => SystemFieldCatalog::all()]);
    }

    /** GET /admissions/config/stage-types — admin. */
    public function stageTypes(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => StageTypeCatalog::all()]);
    }

    /**
     * GET /admissions/config/option-sources/{source}?dependsOn= — any
     * authenticated user (the applicant form uses it directly).
     */
    public function optionSources(Request $request, string $source): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->optionsSources->resolve(strtoupper($source), $request->query('dependsOn'))]);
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
