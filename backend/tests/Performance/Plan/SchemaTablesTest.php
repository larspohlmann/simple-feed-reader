<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class SchemaTablesTest extends TestCase
{
    public function testRealTablesAreKnown(): void
    {
        $plan = new StatementPlan([
            new TablePlan('subscription', 'ref', 'IDX_A', ['user_id'], 900),
            new TablePlan('entry', 'ref', 'idx_entry_feed_root', ['feed_id'], 160),
        ], false, false);

        self::assertSame([], $this->schemaTables()->collectUnknownTables($plan));
    }

    public function testMysqlVirtualTablesAreKnown(): void
    {
        $plan = new StatementPlan([
            new TablePlan('<derived2>', 'ALL', null, [], 10),
            new TablePlan('<subquery3>', 'eq_ref', '<auto_distinct_key>', [], 1),
        ], false, false);

        self::assertSame([], $this->schemaTables()->collectUnknownTables($plan));
    }

    public function testAnUnmappedAliasIsUnknown(): void
    {
        $plan = new StatementPlan([
            new TablePlan('s0_', 'ref', 'IDX_A', ['user_id'], 900),
            new TablePlan('entry', 'ref', 'idx_entry_parent', ['parent_id'], 160),
            new TablePlan('e1_', 'ALL', null, [], 130000),
        ], false, false);

        self::assertSame(['s0_', 'e1_'], $this->schemaTables()->collectUnknownTables($plan));
    }

    private function schemaTables(): SchemaTables
    {
        return new SchemaTables(['entry', 'subscription']);
    }
}
