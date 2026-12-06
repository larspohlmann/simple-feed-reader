<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class BaselineMergeTest extends TestCase
{
    private const KEY = 'A::one 0123456789';

    public function testThreeRunsKeepEachDistinctPlanOnceWithItsLargestRows(): void
    {
        $merged = [];
        foreach ([$this->buildRun('idx_a', 10), $this->buildRun('idx_b', 7), $this->buildRun('idx_a', 25)] as $run) {
            $merged = BaselineMerge::mergeRuns($merged, $run);
        }

        $variants = $merged['counts'][self::KEY]->variants;
        self::assertSame(['idx_a', 'idx_b'], array_map(
            static fn (StatementPlan $variant): ?string => $variant->tables[0]->key,
            $variants,
        ));
        self::assertSame(25, $variants[0]->tables[0]->rowsExaminedPerScan);
    }

    public function testAStatementOrScenarioOfOneRunIsKept(): void
    {
        $merged = BaselineMerge::mergeRuns(
            $this->buildRun('idx_a', 10),
            ['counts' => ['B::two 9876543210' => $this->entry('idx_a', 1)], 'search' => []],
        );

        self::assertSame([self::KEY, 'B::two 9876543210'], array_keys($merged['counts']));
        self::assertSame([], $merged['search']);
    }

    /** @return array<string, array<string, BaselineEntry>> */
    private function buildRun(string $key, int $rows): array
    {
        return ['counts' => [self::KEY => $this->entry($key, $rows)]];
    }

    private function entry(string $key, int $rows): BaselineEntry
    {
        return BaselineEntry::fromStatement(
            'A::one',
            'SELECT ?',
            new StatementPlan([new TablePlan('entry', 'ref', $key, ['feed_id'], $rows)], false, false),
        );
    }
}
