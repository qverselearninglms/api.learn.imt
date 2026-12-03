<?php

namespace App\Modules\Result\Services;

/**
 * Contract C3 — first match wins: item ID number starting CA or EXAM (IDNUMBER), then
 * an enclosing gradebook category whose ID number is CA or EXAM (CATEGORY),
 * else UNMAPPED. A MANUAL mapping is applied by the caller, before this, so
 * it always overrides.
 */
final class MoodleItemClassifier
{
    /**
     * @param array<int, array{parent: int|null, idnumber: string|null}> $categories
     * @return array{component: 'CA'|'EXAM'|'UNMAPPED', source: 'IDNUMBER'|'CATEGORY'|null, categoryIdnumber: string|null}
     */
    public function classify(?string $itemIdnumber, ?int $categoryId, array $categories): array
    {
        $directCategoryIdnumber = $categoryId !== null ? ($categories[$categoryId]['idnumber'] ?? null) : null;

        $id = strtoupper(trim((string) $itemIdnumber));
        if ($id !== '') {
            if (str_starts_with($id, 'EXAM')) {
                return ['component' => 'EXAM', 'source' => 'IDNUMBER', 'categoryIdnumber' => $directCategoryIdnumber];
            }
            if (str_starts_with($id, 'CA')) {
                return ['component' => 'CA', 'source' => 'IDNUMBER', 'categoryIdnumber' => $directCategoryIdnumber];
            }
        }

        // Walk up the category chain (a tutor may nest sub-categories inside CA / EXAM).
        $seen = [];
        $cursor = $categoryId;
        while ($cursor !== null && isset($categories[$cursor]) && ! isset($seen[$cursor])) {
            $seen[$cursor] = true;
            $cat = strtoupper(trim((string) $categories[$cursor]['idnumber']));
            if ($cat === 'CA' || $cat === 'EXAM') {
                return ['component' => $cat, 'source' => 'CATEGORY', 'categoryIdnumber' => $categories[$cursor]['idnumber']];
            }
            $cursor = $categories[$cursor]['parent'];
        }

        return ['component' => 'UNMAPPED', 'source' => null, 'categoryIdnumber' => $directCategoryIdnumber];
    }
}
