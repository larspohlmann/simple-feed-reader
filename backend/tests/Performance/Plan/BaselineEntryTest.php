<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class BaselineEntryTest extends TestCase
{
    public function testTheSamePlanWithOtherRowsIsOneVariant(): void
    {
        $entry = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->plan('idx_a', 10))
            ->withVariant($this->plan('idx_a', 30));

        self::assertCount(1, $entry->variants);
        self::assertSame(30, $entry->variants[0]->tables[0]->rowsExaminedPerScan);
    }

    public function testFewerRowsKeepTheLargerFigure(): void
    {
        $entry = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->plan('idx_a', 30))
            ->withVariant($this->plan('idx_a', 10));

        self::assertSame(30, $entry->variants[0]->tables[0]->rowsExaminedPerScan);
    }

    public function testAnotherKeyIsASecondVariant(): void
    {
        $entry = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->plan('idx_b', 10))
            ->withVariant($this->plan('idx_a', 10));

        self::assertSame(['idx_a', 'idx_b'], array_map(
            static fn (StatementPlan $variant): ?string => $variant->tables[0]->key,
            $entry->variants,
        ));
    }

    public function testOtherUsedKeyPartsAreASecondVariant(): void
    {
        $narrow = new StatementPlan([new TablePlan('entry', 'ref', 'idx_a', ['feed_id'], 10)], false, false);
        $wide = new StatementPlan([new TablePlan('entry', 'ref', 'idx_a', ['feed_id', 'root_id'], 10)], false, false);

        self::assertCount(2, BaselineEntry::fromStatement('A::one', 'SELECT ?', $narrow)->withVariant($wide)->variants);
    }

    public function testAGainedTemporaryTableIsASecondVariant(): void
    {
        $temporary = new StatementPlan([new TablePlan('entry', 'ref', 'idx_a', ['feed_id'], 10)], false, true);

        $entry = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->plan('idx_a', 10));

        self::assertCount(2, $entry->withVariant($temporary)->variants);
    }

    public function testMergingKeepsTheLargerRowsOfEachTable(): void
    {
        $merged = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->join(10, 50))
            ->withVariant($this->join(30, 20));

        self::assertSame([30, 50], array_map(
            static fn (TablePlan $table): int => $table->rowsExaminedPerScan,
            $merged->variants[0]->tables,
        ));
    }

    public function testFindVariantMatchesOnIdentityAlone(): void
    {
        $entry = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->plan('idx_a', 10))
            ->withVariant($this->plan('idx_b', 10));

        self::assertSame('idx_b', $entry->findVariant($this->plan('idx_b', 9999))?->tables[0]->key);
        self::assertNull($entry->findVariant($this->plan('idx_c', 10)));
    }

    public function testWithEntryMergesEveryVariant(): void
    {
        $first = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->plan('idx_a', 10));
        $second = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->plan('idx_a', 40))
            ->withVariant($this->plan('idx_b', 5));

        $merged = $first->withEntry($second);

        self::assertCount(2, $merged->variants);
        self::assertSame(40, $merged->variants[0]->tables[0]->rowsExaminedPerScan);
    }

    public function testTheSqlHeadIsCutToTwoHundredCharacters(): void
    {
        $entry = BaselineEntry::fromStatement('A::one', 'SELECT ' . str_repeat('ä', 300), $this->plan('idx_a', 1));

        self::assertSame(200, mb_strlen($entry->sqlHead));
        self::assertStringEndsWith('…', $entry->sqlHead);
    }

    public function testAShortSqlIsKeptWhole(): void
    {
        $entry = BaselineEntry::fromStatement('A::one', 'SELECT ?', $this->plan('idx_a', 1));

        self::assertSame('SELECT ?', $entry->sqlHead);
    }

    private function plan(string $key, int $rows): StatementPlan
    {
        return new StatementPlan([new TablePlan('entry', 'ref', $key, ['feed_id'], $rows)], false, false);
    }

    private function join(int $entryRows, int $feedRows): StatementPlan
    {
        return new StatementPlan([
            new TablePlan('entry', 'ref', 'idx_a', ['feed_id'], $entryRows),
            new TablePlan('feed', 'eq_ref', 'PRIMARY', ['id'], $feedRows),
        ], false, false);
    }
}
