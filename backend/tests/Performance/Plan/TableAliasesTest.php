<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class TableAliasesTest extends TestCase
{
    public function testItMapsAliasesToTables(): void
    {
        $sql = 'SELECT 1 FROM entry e0_ INNER JOIN entry_state e1_ ON e1_.entry_id = e0_.id '
            . 'LEFT JOIN `subscription` AS s2_ ON s2_.feed_id = e0_.feed_id WHERE e0_.id = 1';

        self::assertSame(
            ['e0_' => 'entry', 'e1_' => 'entry_state', 's2_' => 'subscription'],
            TableAliases::parseAliases($sql),
        );
    }

    public function testATableWithoutAliasIsNotAnAlias(): void
    {
        self::assertSame([], TableAliases::parseAliases('SELECT id FROM entry WHERE id = 1 ORDER BY id'));
    }
}
