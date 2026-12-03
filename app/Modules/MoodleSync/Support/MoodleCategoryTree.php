<?php

namespace App\Modules\MoodleSync\Support;

/**
 * Turns Moodle's flat core_course_get_categories list into the order an
 * admin reads a tree in: every top-level category (parent 0), each followed
 * by all the categories below it, depth first. Used by the "Moodle root
 * category" picker on a major program, so the admin chooses a category by
 * name instead of typing its id.
 *
 * A category whose parent is not in the list (hidden from the web-service
 * user) is treated as a top-level one, so nothing returned is ever lost.
 */
final class MoodleCategoryTree
{
    /**
     * @param array<int, array<string, mixed>> $categories Raw Moodle rows (id, name, parent, sortorder, coursecount, visible, ...).
     * @return array<int, array{id: int, name: string, parentId: int|null, depth: int, path: string, courseCount: int, childCount: int, visible: bool}>
     */
    public static function flatten(array $categories): array
    {
        $byId = [];
        foreach ($categories as $c) {
            if (! isset($c['id'])) {
                continue;
            }
            $byId[(int) $c['id']] = $c;
        }

        $children = [];
        foreach ($byId as $id => $c) {
            $parent = (int) ($c['parent'] ?? 0);
            $children[$parent > 0 && isset($byId[$parent]) ? $parent : 0][] = $id;
        }
        $order = static function (int $a, int $b) use ($byId): int {
            return [(int) ($byId[$a]['sortorder'] ?? 0), (string) ($byId[$a]['name'] ?? ''), $a]
                <=> [(int) ($byId[$b]['sortorder'] ?? 0), (string) ($byId[$b]['name'] ?? ''), $b];
        };
        foreach ($children as &$ids) {
            usort($ids, $order);
        }
        unset($ids);

        $rows = [];
        $visited = [];
        $walk = static function (int $parent, int $depth, array $trail) use (&$walk, &$rows, &$visited, $children, $byId): void {
            foreach ($children[$parent] ?? [] as $id) {
                if (isset($visited[$id])) {
                    continue;   // a malformed parent loop must not recurse forever
                }
                $visited[$id] = true;
                $c = $byId[$id];
                $name = trim((string) ($c['name'] ?? '')) ?: "Category $id";
                $path = [...$trail, $name];
                $rows[] = [
                    'id' => $id,
                    'name' => $name,
                    'parentId' => $parent > 0 ? $parent : null,
                    'depth' => $depth,
                    'path' => implode(' / ', $path),
                    'courseCount' => (int) ($c['coursecount'] ?? 0),
                    'childCount' => count($children[$id] ?? []),
                    'visible' => (bool) ($c['visible'] ?? true),
                ];
                $walk($id, $depth + 1, $path);
            }
        };
        $walk(0, 0, []);

        return $rows;
    }
}
