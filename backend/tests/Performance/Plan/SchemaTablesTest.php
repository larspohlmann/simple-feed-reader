<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class SchemaTablesTest extends TestCase
{
    private const array SCHEMA = ['entry', 'entry_state', 'feed', 'subscription'];

    public function testRealTablesAreKnown(): void
    {
        self::assertSame([], $this->collectUnknownTables('unread-per-subscription'));
    }

    public function testAMaterializedSubqueryOrUnionIsVirtual(): void
    {
        self::assertSame([], $this->collectUnknownTables('in-subquery'));
    }

    public function testANamedDerivedTableIsVirtual(): void
    {
        self::assertSame([], $this->collectUnknownTables('derived-table'));
    }

    public function testACommonTableExpressionIsVirtual(): void
    {
        self::assertSame([], $this->collectUnknownTables('common-table-expression'));
    }

    public function testAnAliasThePlanReaderCannotMapIsUnknown(): void
    {
        self::assertSame(['f1_'], $this->collectUnknownTables('comma-join'));
    }

    /** @return list<string> */
    private function collectUnknownTables(string $fixture): array
    {
        return (new SchemaTables(self::SCHEMA))->collectUnknownTables(PlanFixtures::plan($fixture));
    }
}
