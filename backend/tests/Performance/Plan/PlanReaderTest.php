<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlanReaderTest extends TestCase
{
    public function testItReadsEveryTableOfANestedLoop(): void
    {
        $plan = PlanFixtures::plan('unread-per-subscription');

        self::assertSame(['subscription', 'entry', 'entry_state'], array_map(
            static fn (TablePlan $table): string => $table->table,
            $plan->tables,
        ));
        self::assertSame('IDX_A3C664D3A76ED395', $plan->tables[0]->key);
        self::assertSame('idx_entry_feed_root', $plan->tables[1]->key);
        self::assertSame(['feed_id', 'parent_id'], $plan->tables[1]->usedKeyParts);
        self::assertSame('ref', $plan->tables[1]->accessType);
        self::assertSame(46, $plan->tables[1]->rowsExaminedPerScan);
        self::assertSame('PRIMARY', $plan->tables[2]->key);
        self::assertFalse($plan->usingTemporaryTable);
        self::assertFalse($plan->usingFilesort);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideFixtureTables(): iterable
    {
        yield 'unread-per-subscription' => ['unread-per-subscription', ['subscription', 'entry', 'entry_state']];
        yield 'entry-list-page' => ['entry-list-page', ['entry', 'subscription']];
        yield 'delete-not-exists' => ['delete-not-exists', ['canonical_item', 'entry']];
        yield 'in-subquery' => [
            'in-subquery',
            ['entry', '<materialized_subquery>', 'entry', '<union2,3>', 'subscription'],
        ];
        yield 'full-scan' => ['full-scan', ['entry']];
    }

    /** @param list<string> $expectedTables */
    #[DataProvider('provideFixtureTables')]
    public function testEveryFixtureYieldsRealTableNamesFromItsStatement(string $name, array $expectedTables): void
    {
        $tables = array_map(static fn (TablePlan $table): string => $table->table, PlanFixtures::plan($name)->tables);

        self::assertSame($expectedTables, $tables);
    }

    public function testItFindsFilesortInTheOrderingOperation(): void
    {
        self::assertTrue(PlanFixtures::plan('entry-list-page')->usingFilesort);
    }

    public function testItReadsTheTablesOfADeleteWithASubquery(): void
    {
        $plan = PlanFixtures::plan('delete-not-exists');

        self::assertTrue($plan->readsTable('canonical_item'));
        self::assertTrue($plan->readsTable('entry'));
        self::assertSame('ALL', $plan->tables[0]->accessType);
    }

    public function testItReadsAMaterialisedSubquery(): void
    {
        $plan = PlanFixtures::plan('in-subquery');

        self::assertTrue($plan->readsTable('<materialized_subquery>'));
        self::assertTrue($plan->readsTable('<union2,3>'));
        self::assertTrue($plan->readsTable('subscription'));
        self::assertSame('<auto_key>', $plan->tables[1]->key);
    }

    public function testANamedDerivedTableOrCteIsMarkedMaterialized(): void
    {
        $derived = PlanFixtures::plan('derived-table');
        $commonTableExpression = PlanFixtures::plan('common-table-expression');

        self::assertSame(
            ['dt' => true, 'entry' => false],
            array_column(array_map(self::describeTable(...), $derived->tables), 1, 0),
        );
        self::assertSame(
            ['feed' => false, 'newest' => true, 'entry' => false],
            array_column(array_map(self::describeTable(...), $commonTableExpression->tables), 1, 0),
        );
    }

    public function testItReadsAFullScan(): void
    {
        $plan = PlanFixtures::plan('full-scan');

        self::assertSame('ALL', $plan->tables[0]->accessType);
        self::assertNull($plan->tables[0]->key);
        self::assertSame(153517, $plan->tables[0]->rowsExaminedPerScan);
    }

    public function testItRejectsOutputThatIsNotJson(): void
    {
        $this->expectException(\JsonException::class);

        (new PlanReader())->parsePlan('not json', 'SELECT 1');
    }

    /** @return array{string, bool} */
    private static function describeTable(TablePlan $table): array
    {
        return [$table->table, $table->isMaterialized];
    }
}
