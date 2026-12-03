<?php

namespace App\Modules\Admission\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Program;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Dynamic Admission, API_CONTRACTS.md §1.3 — GET /admissions/config/option-sources/{source}. */
class OptionsSourceResolver
{
    public const SOURCES = ['COUNTRIES', 'STATES', 'LGAS', 'PROGRAMS', 'SESSIONS', 'ENTRY_MODES', 'EXAM_TYPES'];

    /** @return list<array{value: string|int, label: string}> */
    public function resolve(string $source, ?string $dependsOn): array
    {
        return match ($source) {
            'COUNTRIES' => $this->countries(),
            'STATES' => $this->states($dependsOn),
            'LGAS' => $this->lgas($dependsOn),
            'PROGRAMS' => $this->programs(),
            'SESSIONS' => $this->sessions(),
            'ENTRY_MODES' => $this->entryModes(),
            'EXAM_TYPES' => $this->examTypes(),
            default => throw new HttpException(Response::HTTP_NOT_FOUND, 'UNKNOWN_OPTIONS_SOURCE'),
        };
    }

    private function countries(): array
    {
        // Nigeria first (this is a Nigerian university — the overwhelmingly
        // common case), then the rest alphabetically. Not the full ISO-3166
        // list (195 entries) — this is a country-of-origin picker for
        // international applicants, not a full geopolitical reference; the
        // common ones cover the realistic case, and STATES/LGAS (the two
        // sources that actually gate the rest of the form) only ever
        // trigger for "Nigeria".
        $common = [
            'Nigeria', 'Ghana', 'Benin', 'Togo', 'Cameroon', 'Niger', 'Chad', 'Cote d\'Ivoire',
            'Senegal', 'South Africa', 'Kenya', 'Egypt', 'United Kingdom', 'United States',
            'Canada', 'India', 'China', 'United Arab Emirates', 'Saudi Arabia', 'Other',
        ];

        return array_map(fn($c) => ['value' => $c, 'label' => $c], $common);
    }

    private function states(?string $dependsOn): array
    {
        abort_if($dependsOn === null || $dependsOn === '', Response::HTTP_UNPROCESSABLE_ENTITY, 'DEPENDS_ON_REQUIRED');

        // Only real reference data this app has is Nigeria's own states —
        // a non-Nigerian applicant's "state of origin" has no meaningful
        // answer here, so this deliberately returns empty rather than
        // guessing at another country's subdivisions.
        if ($dependsOn !== 'Nigeria') {
            return [];
        }

        return array_map(fn($s) => ['value' => $s, 'label' => $s], NigerianGeography::states());
    }

    private function lgas(?string $dependsOn): array
    {
        abort_if($dependsOn === null || $dependsOn === '', Response::HTTP_UNPROCESSABLE_ENTITY, 'DEPENDS_ON_REQUIRED');

        return array_map(fn($l) => ['value' => $l, 'label' => $l], NigerianGeography::lgasFor($dependsOn));
    }

    private function programs(): array
    {
        return Program::query()->where('is_active', true)->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn(Program $p) => ['value' => $p->id, 'label' => $p->name])
            ->values()->all();
    }

    private function sessions(): array
    {
        return AcademicSession::query()->orderByDesc('start_date')
            ->get(['id', 'name'])
            ->map(fn(AcademicSession $s) => ['value' => $s->id, 'label' => $s->name])
            ->values()->all();
    }

    private function entryModes(): array
    {
        return [
            ['value' => 'UTME', 'label' => 'UTME'],
            ['value' => 'DIRECT_ENTRY', 'label' => 'Direct Entry'],
            ['value' => 'TRANSFER', 'label' => 'Transfer'],
        ];
    }

    private function examTypes(): array
    {
        return [
            ['value' => 'WAEC', 'label' => 'WAEC'],
            ['value' => 'NECO', 'label' => 'NECO'],
            ['value' => 'NABTEB', 'label' => 'NABTEB'],
            ['value' => 'GCE', 'label' => 'GCE'],
        ];
    }
}
