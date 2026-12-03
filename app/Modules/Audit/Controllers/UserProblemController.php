<?php

namespace App\Modules\Audit\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\UserProblemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Student problems (2026-11-19) - admins and super admins. */
class UserProblemController extends Controller
{
    public function __construct(private readonly UserProblemService $problems)
    {
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'Only admins can see student problems.');

        return $user;
    }

    public function summary(Request $request): JsonResponse
    {
        $this->admin($request);

        return response()->json(['data' => $this->problems->summary()]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate([
            'state' => ['nullable', 'in:OPEN,ESCALATED,RESOLVED,ALL'],
            'page' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json($this->problems->list($data['state'] ?? 'OPEN', (int) ($data['page'] ?? 1), $data['search'] ?? null, $data['action'] ?? null));
    }

    public function escalate(Request $request, int $id): JsonResponse
    {
        $actor = $this->admin($request);
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:2000']]);
        $this->problems->escalate($id, $data['note'], $actor);

        return response()->json(['message' => 'Escalated to the super admins.']);
    }

    public function resolve(Request $request, int $id): JsonResponse
    {
        $actor = $this->admin($request);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        $this->problems->resolve($id, $data['note'] ?? null, $actor);

        return response()->json(['message' => 'Marked as resolved.']);
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $this->problems->reopen($id);

        return response()->json(['message' => 'Reopened.']);
    }
}
