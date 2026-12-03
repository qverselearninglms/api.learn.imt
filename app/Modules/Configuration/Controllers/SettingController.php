<?php

namespace App\Modules\Configuration\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Configuration\Setting;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Configuration\Requests\CreateSettingRequest;
use App\Modules\Configuration\Requests\UpdateSettingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SettingController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $query = Setting::query();
        if ($request->filled('group')) {
            $query->where('group', $request->string('group'));
        }

        $perPage = min(max((int) $request->integer('limit', 20), 1), 100);
        $paginator = $query->orderBy('group')->orderBy('key')->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Setting $s) => $this->serialize($s))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function show(Request $request, Setting $setting): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json($this->serialize($setting));
    }

    public function showByKey(Request $request, string $key): JsonResponse
    {
        $this->requireAdmin($request);
        $setting = Setting::query()->where('key', $key)->firstOrFail();

        return response()->json($this->serialize($setting));
    }

    public function store(CreateSettingRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        abort_if(
            Setting::query()->where('key', $payload['key'])->exists(),
            Response::HTTP_CONFLICT,
            'A setting with this key already exists.'
        );

        $setting = Setting::query()->create($payload);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Setting', 'entityId' => $setting->id, 'newValues' => $payload]);

        return response()->json($this->serialize($setting), Response::HTTP_CREATED);
    }

    public function update(UpdateSettingRequest $request, Setting $setting): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $setting->only(['key', 'value', 'group']);

        $setting->update($payload);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Setting', 'entityId' => $setting->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json($this->serialize($setting->fresh()));
    }

    public function destroy(Request $request, Setting $setting): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = $setting->only(['key', 'value', 'group']);
        $setting->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Setting', 'entityId' => $setting->id, 'oldValues' => $old]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(Setting $s): array
    {
        $isSecret = $this->isSecretKey($s->key);

        return [
            'id' => $s->id,
            'key' => $s->key,
            'value' => $isSecret ? null : $s->value,
            'isSecret' => $isSecret,
            'isSet' => $isSecret ? filled($s->value) : null,
            'maskedValue' => $isSecret ? $this->maskValue($s->value) : null,
            'group' => $s->group,
            'createdAt' => optional($s->created_at)?->toISOString(),
            'updatedAt' => optional($s->updated_at)?->toISOString(),
        ];
    }

    /**
     * Backend brief item 0 (2026-09-28): the settings API returned every
     * value in plain text, including the FCMB/Credo payment-gateway
     * secret keys and Credo's webhook token — any admin session (or a
     * leaked admin token) could read them. Until a real `is_secret`
     * column + encrypted storage ships (sandbox/secret-settings), this
     * masks by key name using the same pattern the frontend already
     * applies defensively. `PATCH`/`POST` still accept and persist the
     * raw value (write stays open) — only the read side is masked.
     */
    private function isSecretKey(string $key): bool
    {
        return (bool) preg_match('/(secret|password|token|private_key|gateway_key)/i', $key);
    }

    private function maskValue(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        if (preg_match('/^[a-z]{2,6}_(live|test)_(.+)$/i', $value, $m) && strlen($m[2]) >= 4) {
            return substr($value, 0, strpos($value, $m[2])) . '••••' . substr($m[2], -4);
        }

        if (strlen($value) >= 12) {
            return '••••' . substr($value, -4);
        }

        return '••••';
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
