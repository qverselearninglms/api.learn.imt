<?php

namespace App\Modules\StructureDeletion\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StructureDeletion\Exceptions\StructureDeletionException;
use App\Modules\StructureDeletion\ImpactService;
use App\Modules\StructureDeletion\ImpactToken;
use App\Modules\StructureDeletion\Requests\ExecuteStructureDeletionRequest;
use App\Modules\StructureDeletion\StructureDeletionExecutor;
use App\Modules\StructureDeletion\SubjectResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Smart delete for academic-structure records —
 * docs/structure-deletion/API_CONTRACT.md. super_admin only, reads included.
 */
class StructureDeletionController extends Controller
{
    public function __construct(
        private readonly SubjectResolver $resolver,
        private readonly ImpactService $impacts,
        private readonly StructureDeletionExecutor $executor,
    ) {
    }

    public function impact(Request $request, string $type, int $id): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        $impact = $this->impacts->compute($this->resolver->resolve($type, $id));
        $token = ImpactToken::issue($type, $id, (int) $actor->id, ImpactService::fingerprint($impact));

        return response()->json(['data' => $token + $this->impacts->present($impact)]);
    }

    public function destroy(ExecuteStructureDeletionRequest $request, string $type, int $id): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $validated = $request->validated();

        $data = $this->executor->execute($actor, $type, $id, $validated['impactId'], $validated['confirmation'], $request->reassignments());

        return response()->json(['data' => $data]);
    }

    private function requireSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');

        if (! $user->hasAnyRole('super_admin')) {
            throw StructureDeletionException::make('FORBIDDEN', 'Only a super admin may delete structure records.', [], Response::HTTP_FORBIDDEN);
        }

        return $user;
    }
}
