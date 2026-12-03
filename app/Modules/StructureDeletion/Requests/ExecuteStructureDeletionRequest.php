<?php

namespace App\Modules\StructureDeletion\Requests;

use App\Models\User;
use App\Modules\StructureDeletion\Exceptions\StructureDeletionException;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\Response;

/** POST /academic/structure/{type}/{id}/delete — API_CONTRACT.md endpoint 2. */
class ExecuteStructureDeletionRequest extends FormRequest
{
    /** super_admin only — checked here so a non-super-admin gets 403 FORBIDDEN, never a 422 about the body. */
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user instanceof User) {
            return false;
        }
        $user->loadMissing('roles');

        return $user->hasAnyRole('super_admin');
    }

    protected function failedAuthorization(): void
    {
        throw StructureDeletionException::make('FORBIDDEN', 'Only a super admin may delete structure records.', [], Response::HTTP_FORBIDDEN);
    }

    public function rules(): array
    {
        return [
            'impactId' => ['required', 'string'],
            'confirmation' => ['required', 'string', 'max:500'],
            'reassignments' => ['sometimes', 'array', 'max:100'],
            'reassignments.*' => ['array'],
            'reassignments.*.key' => ['required', 'string', 'max:150', 'distinct'],
            'reassignments.*.targetId' => ['required', 'integer', 'min:1'],
        ];
    }

    /** @return list<array{key: string, targetId: int}> */
    public function reassignments(): array
    {
        return array_values(array_map(
            fn (array $r) => ['key' => (string) $r['key'], 'targetId' => (int) $r['targetId']],
            $this->validated('reassignments', [])
        ));
    }
}
