<?php

namespace Tests\Unit\Result;

use App\Modules\Result\Services\ScoreCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Contract "definition of done": an offering with two CA items (10 + 20 marks)
 * and one exam item (70 marks) under a 30/70 scheme, hand-calculated.
 */
class ScoreCalculatorTest extends TestCase
{
    private ScoreCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new ScoreCalculator();
    }

    private function ca(?float $a, ?float $b): array
    {
        return [['name' => 'CA1', 'earned' => $a, 'max' => 10], ['name' => 'CA2', 'earned' => $b, 'max' => 20]];
    }

    public function test_raw_ca_is_sum_of_marks_scaled_to_the_weight(): void
    {
        // (8 + 15) / (10 + 20) * 30 = 23.00 ; Σmax already equals the weight so it is simply the sum.
        $this->assertSame(['score' => 23.0, 'missing' => []], $this->calc->rawComponent($this->ca(8, 15), 30));
    }

    public function test_raw_scales_when_item_maxes_do_not_equal_the_weight(): void
    {
        // 45 / 70 * 70 = 45 ; a 50-mark exam scaled to 70: 40/50*70 = 56
        $this->assertSame(56.0, $this->calc->rawComponent([['name' => 'EXAM', 'earned' => 40, 'max' => 50]], 70)['score']);
    }

    public function test_a_missing_item_counts_zero_and_is_reported(): void
    {
        // CA2 ungraded: 8 / 30 * 30 = 8.00, CA2 flagged missing
        $this->assertSame(['score' => 8.0, 'missing' => ['CA2']], $this->calc->rawComponent($this->ca(8, null), 30));
    }

    public function test_no_graded_item_at_all_gives_null_and_lists_every_item(): void
    {
        $this->assertSame(['score' => null, 'missing' => ['CA1', 'CA2']], $this->calc->rawComponent($this->ca(null, null), 30));
    }

    public function test_no_items_or_no_weight_gives_null(): void
    {
        $this->assertNull($this->calc->rawComponent([], 30)['score']);
        $this->assertNull($this->calc->rawComponent($this->ca(8, 15), null)['score']);
    }

    public function test_raw_rounds_half_up_to_two_decimals(): void
    {
        // 1 / 3 * 30 = 10.00 ; 1 / 7 * 70 = 10 ; 2 / 3 of 10-mark item to weight 30: 6.6666 -> 20 (2/3*30)
        $this->assertSame(20.0, $this->calc->rawComponent([['name' => 'a', 'earned' => 2, 'max' => 3]], 30)['score']);
        // 1/8 * 30 = 3.75 ; 1/16 * 30 = 1.875 -> 1.88
        $this->assertSame(1.88, $this->calc->rawComponent([['name' => 'a', 'earned' => 1, 'max' => 16]], 30)['score']);
    }

    public function test_effective_without_adjustments_is_raw_and_total_is_the_sum(): void
    {
        $r = $this->calc->effective(23.0, 56.0, [], 30, 70);
        $this->assertSame([23.0, 56.0, 79.0], [$r['ca'], $r['exam'], $r['total']]);
    }

    public function test_add_adjustment_is_clamped_to_the_component_weight_and_reported(): void
    {
        // CA 23 + 10 => 33, clamped to 30 (delta 7, capped)
        $r = $this->calc->effective(23.0, 56.0, [['component' => 'CA', 'mode' => 'ADD', 'value' => 10]], 30, 70);
        $this->assertSame(30.0, $r['ca']);
        $this->assertSame(86.0, $r['total']);
        $this->assertSame(7.0, $r['steps'][0]['delta']);
        $this->assertTrue($r['steps'][0]['capped']);
    }

    public function test_negative_add_cannot_go_below_zero(): void
    {
        $r = $this->calc->effective(5.0, 56.0, [['component' => 'CA', 'mode' => 'ADD', 'value' => -9]], 30, 70);
        $this->assertSame(0.0, $r['ca']);
        $this->assertTrue($r['steps'][0]['capped']);
        $this->assertSame(-5.0, $r['steps'][0]['delta']);
    }

    public function test_set_fills_a_missing_component_before_add_deltas(): void
    {
        // exam missing: SET 40 first, then ADD +5 => 45, regardless of listing order
        $r = $this->calc->effective(20.0, null, [['component' => 'EXAM', 'mode' => 'ADD', 'value' => 5], ['component' => 'EXAM', 'mode' => 'SET', 'value' => 40]], 30, 70);
        $this->assertSame(45.0, $r['exam']);
        $this->assertSame(65.0, $r['total']);
    }

    public function test_add_on_a_missing_component_is_not_applicable(): void
    {
        $r = $this->calc->effective(20.0, null, [['component' => 'EXAM', 'mode' => 'ADD', 'value' => 5]], 30, 70);
        $this->assertNull($r['exam']);
        $this->assertSame(20.0, $r['total']);
    }

    public function test_both_components_missing_gives_null_total(): void
    {
        $this->assertNull($this->calc->effective(null, null, [], 30, 70)['total']);
    }

    public function test_half_up_integer_rounding_of_the_total(): void
    {
        $this->assertSame(69.0, $this->calc->effective(23.5, 45.4, [], 30, 70, 'HALF_UP_INTEGER')['total']);   // 68.9 -> 69
        $this->assertSame(69.0, $this->calc->effective(23.5, 45.0, [], 30, 70, 'HALF_UP_INTEGER')['total']);   // 68.5 -> 69
        $this->assertSame(68.0, $this->calc->effective(23.49, 45.0, [], 30, 70, 'HALF_UP_INTEGER')['total']);  // 68.49 -> 68
        $this->assertSame(68.49, $this->calc->effective(23.49, 45.0, [], 30, 70, 'NONE')['total']);
    }
}
