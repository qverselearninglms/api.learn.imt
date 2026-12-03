<?php

namespace App\Modules\Result\Services;

use App\Modules\MoodleSync\Services\MoodleDbReader;

/**
 * Read-only view of one Moodle course's gradebook, straight from Moodle's
 * own tables through the existing MoodleDbReader (audit Q2: kept instead of
 * gradereport_user_get_grade_items web-service calls — one query per course,
 * and it exposes idnumber / categoryid / itemtype in a single read).
 * Split out so tests can bind a fake without a Moodle database.
 */
class MoodleGradebookReader
{
    public function __construct(private readonly MoodleDbReader $moodleDb)
    {
    }

    /**
     * Numeric, gradable activity/manual items only. Course/category totals are
     * excluded here (C3: always ignored); non-numeric (scale/text) items too.
     *
     * @return list<array{id: int, name: string, idnumber: string|null, categoryId: int|null, max: float, weight: float|null}>
     */
    public function items(int $moodleCourseId): array
    {
        return $this->moodleDb->table('grade_items')
            ->where('courseid', $moodleCourseId)
            ->whereIn('itemtype', ['mod', 'manual'])
            ->where('gradetype', 1)
            ->get()
            ->map(fn ($i) => [
                'id' => (int) $i->id,
                'name' => (string) ($i->itemname ?? "Item {$i->id}"),
                'idnumber' => $i->idnumber !== null && $i->idnumber !== '' ? (string) $i->idnumber : null,
                'categoryId' => $i->categoryid !== null ? (int) $i->categoryid : null,
                'max' => (float) $i->grademax,
                'weight' => isset($i->aggregationcoef2) && (float) $i->aggregationcoef2 > 0 ? (float) $i->aggregationcoef2 : null,
            ])->values()->all();
    }

    /**
     * Gradebook category tree with each category's own ID number (stored on
     * the category's grade_item row, itemtype = 'category').
     *
     * @return array<int, array{parent: int|null, idnumber: string|null, weight: float|null}>
     */
    public function categories(int $moodleCourseId): array
    {
        $catItems = $this->moodleDb->table('grade_items')->where('courseid', $moodleCourseId)->where('itemtype', 'category')->get();
        $idnumbers = $catItems->pluck('idnumber', 'iteminstance');
        // aggregationcoef2 = the category's normalised weight inside its parent (natural aggregation).
        $catWeights = $catItems->mapWithKeys(fn ($i) => [$i->iteminstance => isset($i->aggregationcoef2) && (float) $i->aggregationcoef2 > 0 ? (float) $i->aggregationcoef2 : null]);

        $out = [];
        foreach ($this->moodleDb->table('grade_categories')->where('courseid', $moodleCourseId)->get() as $c) {
            $idn = $idnumbers[$c->id] ?? null;
            $out[(int) $c->id] = ['parent' => $c->parent !== null && (int) $c->parent > 0 ? (int) $c->parent : null, 'idnumber' => $idn !== null && $idn !== '' ? (string) $idn : null, 'weight' => $catWeights[$c->id] ?? null];
        }

        return $out;
    }

    /**
     * Only graded cells (finalgrade not null) — an absent cell means "no grade".
     *
     * @param list<int> $itemIds
     * @return list<array{itemId: int, userId: int, grade: float, feedback: string|null, modifiedAt: int|null}>
     */
    public function grades(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return $this->moodleDb->table('grade_grades')
            ->whereIn('itemid', $itemIds)->whereNotNull('finalgrade')
            ->get()
            ->map(fn ($g) => [
                'itemId' => (int) $g->itemid,
                'userId' => (int) $g->userid,
                'grade' => (float) $g->finalgrade,
                'feedback' => $g->feedback,
                'modifiedAt' => $g->timemodified ? (int) $g->timemodified : null,
            ])->values()->all();
    }
}
