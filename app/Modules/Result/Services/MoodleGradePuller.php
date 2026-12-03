<?php

namespace App\Modules\Result\Services;

use App\Models\Course\CourseOffering;
use App\Models\MoodleSync\MoodleGradeItemMapping;
use App\Models\MoodleSync\MoodleSyncGrade;
use App\Models\MoodleSync\MoodleSyncUser;
use Carbon\Carbon;
use RuntimeException;

/**
 * Pulls ONE offering's gradebook from Moodle: item mappings (C3
 * classification, MANUAL rows never overwritten), per-student cells into
 * moodle_sync_grades, then hands over to OfferingRecomputer for the
 * grade rows.
 */
class MoodleGradePuller
{
    public function __construct(
        private readonly MoodleGradebookReader $reader,
        private readonly MoodleItemClassifier $classifier,
        private readonly OfferingRecomputer $recomputer,
    ) {
    }

    /** @return array{created: int, updated: int, skipped: int, drift: int} */
    public function pull(CourseOffering $offering): array
    {
        $sync = $offering->moodleSyncCourse;
        if ($sync === null || $sync->moodle_course_id === null) {
            throw new RuntimeException('This offering is not linked to a Moodle course.');
        }

        $moodleCourseId = (int) $sync->moodle_course_id;
        $items = $this->reader->items($moodleCourseId);
        $categories = $this->reader->categories($moodleCourseId);

        $existing = MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $sync->id)->get()->keyBy('moodle_grade_item_id');
        foreach ($items as $item) {
            $row = $existing->get($item['id']);
            $common = ['item_name' => $item['name'], 'item_idnumber' => $item['idnumber'], 'grade_max' => $item['max'], 'moodle_weight' => $this->effectiveWeight($item, $categories)];

            if ($row !== null && $row->source === 'MANUAL') {
                $row->update($common + ['category_idnumber' => $categories[$item['categoryId']]['idnumber'] ?? null]);
                continue;
            }

            $c = $this->classifier->classify($item['idnumber'], $item['categoryId'], $categories);
            MoodleGradeItemMapping::query()->updateOrCreate(
                ['moodle_sync_course_id' => $sync->id, 'moodle_grade_item_id' => $item['id']],
                $common + ['category_idnumber' => $c['categoryIdnumber'], 'component' => $c['component'], 'source' => $c['source']]
            );
        }

        $itemNames = collect($items)->keyBy('id');
        $cells = $this->reader->grades($itemNames->keys()->all());
        $syncUsers = MoodleSyncUser::query()->whereIn('moodle_user_id', collect($cells)->pluck('userId')->unique())->get()->keyBy('moodle_user_id');

        foreach ($cells as $cell) {
            $syncUser = $syncUsers->get($cell['userId']);
            if ($syncUser === null) {
                continue;
            }
            MoodleSyncGrade::query()->updateOrCreate(
                ['moodle_sync_course_id' => $sync->id, 'moodle_sync_user_id' => $syncUser->id, 'moodle_grade_item_id' => $cell['itemId']],
                [
                    'item_name' => $itemNames[$cell['itemId']]['name'],
                    'grade' => $cell['grade'],
                    'max_grade' => $itemNames[$cell['itemId']]['max'],
                    'feedback' => $cell['feedback'],
                    'graded_at' => $cell['modifiedAt'] ? Carbon::createFromTimestamp($cell['modifiedAt']) : null,
                    'last_sync_at' => now(),
                ]
            );
        }

        // A grade a tutor cleared in Moodle since the last pull must stop counting.
        $liveKeys = collect($cells)->map(fn ($c) => ($syncUsers->get($c['userId'])?->id).':'.$c['itemId'])->flip();
        MoodleSyncGrade::query()->where('moodle_sync_course_id', $sync->id)->whereIn('moodle_grade_item_id', $itemNames->keys())
            ->get()->each(function (MoodleSyncGrade $g) use ($liveKeys) {
                if (! $liveKeys->has($g->moodle_sync_user_id.':'.$g->moodle_grade_item_id)) {
                    $g->delete();
                }
            });

        return $this->recomputer->run($offering->fresh(), true);
    }

    /**
     * Course-wide weight of an item = its own normalised weight x the weights of every
     * enclosing category below the course root. Null when Moodle gives the item no weight.
     *
     * @param array{weight?: float|null, categoryId: int|null} $item
     * @param array<int, array{parent: int|null, idnumber: string|null, weight?: float|null}> $categories
     */
    private function effectiveWeight(array $item, array $categories): ?float
    {
        $w = $item['weight'] ?? null;
        if ($w === null) {
            return null;
        }

        $seen = [];
        $cursor = $item['categoryId'];
        while ($cursor !== null && isset($categories[$cursor]) && ! isset($seen[$cursor]) && $categories[$cursor]['parent'] !== null) {
            $seen[$cursor] = true;
            $w *= $categories[$cursor]['weight'] ?? 1.0;
            $cursor = $categories[$cursor]['parent'];
        }

        return round($w, 6);
    }
}
