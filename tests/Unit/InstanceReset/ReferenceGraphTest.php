<?php

namespace Tests\Unit\InstanceReset;

use App\Modules\InstanceReset\ReferenceGraph;
use App\Modules\InstanceReset\ResetCatalogue;
use PHPUnit\Framework\TestCase;

/**
 * Pure logic, no DB — the safety-critical property of the whole feature:
 * deleting tables in the computed order must never violate a real FK.
 */
class ReferenceGraphTest extends TestCase
{
    public function test_deletion_order_never_violates_a_cascade_or_restrict_edge(): void
    {
        $tables = ResetCatalogue::allTables();
        $order = ReferenceGraph::deletionOrder($tables);

        $this->assertSame(count($tables), count($order), 'every catalogued table must appear exactly once in the order');
        $this->assertSame(count($tables), count(array_unique($order)), 'no duplicates');

        $pos = array_flip($order);
        foreach (ReferenceGraph::edges() as [$child, $col, $parent, $onDelete]) {
            if ($onDelete === 'setNull' || $child === $parent || ! isset($pos[$child]) || ! isset($pos[$parent])) {
                continue;
            }
            $this->assertLessThan(
                $pos[$parent],
                $pos[$child],
                "{$child}.{$col} ({$onDelete}) must be deleted before {$parent}, but the computed order has it after"
            );
        }
    }

    public function test_every_table_in_the_graph_is_in_the_catalogue(): void
    {
        $known = array_fill_keys(ResetCatalogue::allTables(), true);
        $preserved = array_fill_keys(array_keys(ResetCatalogue::RESET_PROTECTED_TABLES), true);

        foreach (ReferenceGraph::edges() as [$child, , $parent]) {
            foreach ([$child, $parent] as $t) {
                $this->assertTrue(
                    isset($known[$t]) || isset($preserved[$t]) || $t === 'roles' || $t === 'permissions',
                    "table '{$t}' appears in ReferenceGraph but is not in ResetCatalogue (RESET_TABLES, RESET_PARTIAL_TABLES or RESET_PROTECTED_TABLES) — add it so the reset knows what it is"
                );
            }
        }
    }
}
