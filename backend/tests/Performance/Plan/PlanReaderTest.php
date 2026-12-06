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
        yield 'range-checked' => ['range-checked', ['subscription', 'entry']];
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

    public function testAnInsertTargetIsNotAReadTable(): void
    {
        $plan = PlanFixtures::plan('insert-select-target');

        self::assertNotContains('ALL', array_map(
            static fn (TablePlan $table): string => $table->accessType,
            $plan->tables,
        ));
        self::assertSame(['entry', 'entry', 'subscription', 'entry_state'], array_map(
            static fn (TablePlan $table): string => $table->table,
            $plan->tables,
        ));
    }

    public function testAnInsertTargetIsLeftOutWhenItIsAlsoTheSelectedTable(): void
    {
        $plan = PlanFixtures::plan('insert-select-grouped');

        self::assertSame(
            [['trending_story_entry', 'ref'], ['trending_story_entry', 'range']],
            array_map(
                static fn (TablePlan $table): array => [$table->table, $table->accessType],
                $plan->tables,
            ),
        );
    }

    public function testAnUpdateTargetIsStillReadWithItsAccessType(): void
    {
        $plan = PlanFixtures::plan('update-target');

        self::assertSame('trending_story_entry', $plan->tables[0]->table);
        self::assertSame('index', $plan->tables[0]->accessType);
    }

    public function testADeleteTargetIsStillReadWithItsAccessType(): void
    {
        $plan = PlanFixtures::plan('delete-target');

        self::assertSame('trending_story_entry', $plan->tables[0]->table);
        self::assertSame('ALL', $plan->tables[0]->accessType);
    }

    public function testARangeCheckedTableIsNotReadAsAFullScan(): void
    {
        $plan = PlanFixtures::plan('range-checked');

        self::assertSame('ref', $plan->tables[0]->accessType);
        self::assertSame('range_checked', $plan->tables[1]->accessType);
    }

    public function testItReadsTheRowsGoingIntoAFilesort(): void
    {
        $plan = PlanFixtures::plan('entry-list-page');

        self::assertSame(76758, $plan->largestFilesortInputRows);
        self::assertSame(0, $plan->largestTemporaryTableInputRows);
    }

    public function testItReadsTheRowsGoingIntoAFilesortAndATemporaryTableOfTheSameOperation(): void
    {
        $plan = PlanFixtures::plan('liked-list');

        self::assertSame(24862, $plan->largestFilesortInputRows);
        self::assertSame(24862, $plan->largestTemporaryTableInputRows);
    }

    public function testItReadsTheRowsGoingIntoATemporaryTableWithoutAFilesort(): void
    {
        $plan = PlanFixtures::plan('viewed-story-ids');

        self::assertSame(0, $plan->largestFilesortInputRows);
        self::assertSame(1, $plan->largestTemporaryTableInputRows);
    }

    public function testItKeepsTheLargestInputOfSeveralSortingOperations(): void
    {
        $plan = PlanFixtures::plan('saved-search-members-all');

        self::assertSame(101, $plan->largestFilesortInputRows);
        self::assertSame(101, $plan->largestTemporaryTableInputRows);
    }

    public function testASubqueryBeneathTheSortDoesNotCountAsItsInput(): void
    {
        $plan = PlanFixtures::plan('labels-by-entry-ids');

        self::assertSame(13, $plan->largestFilesortInputRows);
    }

    public function testAPlanWithoutASortReadsNoSortInput(): void
    {
        $plan = PlanFixtures::plan('full-scan');

        self::assertSame(0, $plan->largestFilesortInputRows);
        self::assertSame(0, $plan->largestTemporaryTableInputRows);
    }

    public function testItDerivesTheInputThroughAWrapperLastInTheJoin(): void
    {
        $json = (string) json_encode(['query_block' => ['ordering_operation' => [
            'using_filesort' => true,
            'nested_loop' => [
                ['table' => ['table_name' => 'entry', 'rows_produced_per_join' => 7]],
                ['buffer_result' => ['nested_loop' => [
                    ['table' => ['table_name' => 'feed', 'rows_produced_per_join' => 42]],
                ]]],
            ],
        ]]]);

        $plan = (new PlanReader())->parsePlan($json, 'SELECT 1');

        self::assertSame(42, $plan->largestFilesortInputRows);
    }

    public function testAFlaggedOperationWithNoDerivableInputIsUnknown(): void
    {
        $json = (string) json_encode(['query_block' => ['ordering_operation' => [
            'using_filesort' => true,
            'nested_loop' => [['table' => ['table_name' => 'entry']]],
        ]]]);

        $plan = (new PlanReader())->parsePlan($json, 'SELECT 1');

        self::assertSame(StatementPlan::UNKNOWN_INPUT_ROWS, $plan->largestFilesortInputRows);
        self::assertSame(0, $plan->largestTemporaryTableInputRows);
    }

    public function testAnUnknownInputIsNotHiddenByALargerKnownOne(): void
    {
        $json = (string) json_encode(['query_block' => ['ordering_operation' => [
            'using_filesort' => true,
            'nested_loop' => [['table' => ['table_name' => 'entry', 'rows_produced_per_join' => 5]]],
            'grouping_operation' => ['using_filesort' => true, 'windowing' => ['functions' => ['row_number']]],
        ]]]);

        $plan = (new PlanReader())->parsePlan($json, 'SELECT 1');

        self::assertSame(StatementPlan::UNKNOWN_INPUT_ROWS, $plan->largestFilesortInputRows);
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
