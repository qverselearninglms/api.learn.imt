<?php

namespace Tests\Unit\MoodleSync;

use App\Modules\MoodleSync\Support\MoodleCategoryTree;
use PHPUnit\Framework\TestCase;

class MoodleCategoryTreeTest extends TestCase
{
    public function test_roots_come_first_each_followed_by_everything_below_it(): void
    {
        $rows = MoodleCategoryTree::flatten([
            ['id' => 5, 'name' => '100 Level', 'parent' => 3, 'sortorder' => 1, 'coursecount' => 12],
            ['id' => 1, 'name' => 'Miscellaneous', 'parent' => 0, 'sortorder' => 2],
            ['id' => 2, 'name' => 'ESUT ODL', 'parent' => 0, 'sortorder' => 1],
            ['id' => 3, 'name' => 'Computer Science', 'parent' => 4, 'sortorder' => 1],
            ['id' => 4, 'name' => 'Physical Sciences', 'parent' => 2, 'sortorder' => 1],
        ]);

        $this->assertSame([2, 4, 3, 5, 1], array_column($rows, 'id'));
        $this->assertSame([0, 1, 2, 3, 0], array_column($rows, 'depth'));
        $this->assertSame('ESUT ODL / Physical Sciences / Computer Science / 100 Level', $rows[3]['path']);
        $this->assertNull($rows[0]['parentId']);
        $this->assertSame(1, $rows[0]['childCount']);
        $this->assertSame(12, $rows[3]['courseCount']);
    }

    public function test_a_category_whose_parent_is_missing_is_listed_as_top_level(): void
    {
        $rows = MoodleCategoryTree::flatten([['id' => 9, 'name' => 'Orphan', 'parent' => 77]]);

        $this->assertSame(9, $rows[0]['id']);
        $this->assertSame(0, $rows[0]['depth']);
    }

    public function test_a_parent_loop_does_not_recurse_forever(): void
    {
        $rows = MoodleCategoryTree::flatten([
            ['id' => 1, 'name' => 'A', 'parent' => 2],
            ['id' => 2, 'name' => 'B', 'parent' => 1],
            ['id' => 3, 'name' => 'Root', 'parent' => 0],
        ]);

        $this->assertSame([3], array_column($rows, 'id'));
    }
}
