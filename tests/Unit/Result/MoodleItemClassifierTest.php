<?php

namespace Tests\Unit\Result;

use App\Modules\Result\Services\MoodleItemClassifier;
use PHPUnit\Framework\TestCase;

/** Contract C3: item ID number first, then category ID number (walking up), else UNMAPPED. */
class MoodleItemClassifierTest extends TestCase
{
    private function categories(): array
    {
        return [
            1 => ['parent' => null, 'idnumber' => null],
            2 => ['parent' => 1, 'idnumber' => 'CA'],
            3 => ['parent' => 1, 'idnumber' => 'exam'],
            4 => ['parent' => 2, 'idnumber' => null],   // sub-category inside CA
        ];
    }

    public function test_item_idnumber_prefix_wins_first(): void
    {
        $c = new MoodleItemClassifier();
        $this->assertSame(['component' => 'CA', 'source' => 'IDNUMBER', 'categoryIdnumber' => 'CA'], $c->classify('CA_QUIZ2', 2, $this->categories()));
        $this->assertSame('EXAM', $c->classify('exam1', 2, $this->categories())['component']);   // idnumber beats the CA category
        $this->assertSame('IDNUMBER', $c->classify('EXAM', null, [])['source']);
    }

    public function test_category_idnumber_is_used_when_the_item_has_none(): void
    {
        $c = new MoodleItemClassifier();
        $this->assertSame(['component' => 'EXAM', 'source' => 'CATEGORY', 'categoryIdnumber' => 'exam'], $c->classify(null, 3, $this->categories()));
        $this->assertSame('CATEGORY', $c->classify('HOMEWORK', 2, $this->categories())['source']);
    }

    public function test_nested_subcategory_inherits_from_its_ancestor(): void
    {
        $r = (new MoodleItemClassifier())->classify(null, 4, $this->categories());
        $this->assertSame(['CA', 'CATEGORY'], [$r['component'], $r['source']]);
    }

    public function test_unmatched_is_unmapped(): void
    {
        $r = (new MoodleItemClassifier())->classify('MISC', 1, $this->categories());
        $this->assertSame(['UNMAPPED', null], [$r['component'], $r['source']]);
        $this->assertSame('UNMAPPED', (new MoodleItemClassifier())->classify(null, null, [])['component']);
    }

    public function test_a_category_cycle_does_not_loop_forever(): void
    {
        $cats = [1 => ['parent' => 2, 'idnumber' => null], 2 => ['parent' => 1, 'idnumber' => null]];
        $this->assertSame('UNMAPPED', (new MoodleItemClassifier())->classify(null, 1, $cats)['component']);
    }
}
