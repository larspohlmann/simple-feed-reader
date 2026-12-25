<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\CollapseKeyDql;
use PHPUnit\Framework\TestCase;

final class CollapseKeyDqlTest extends TestCase
{
    public function testEachKeyNamesItsKindSoEqualValuesOfTwoKindsStayApart(): void
    {
        self::assertSame(['url:7', 'item:7', 'crossPost:7'], CollapseKeyDql::buildKeys('7', 7, '7'));
    }

    public function testAMissingValueGivesNoKey(): void
    {
        self::assertSame(['item:7'], CollapseKeyDql::buildKeys(null, 7, null));
        self::assertSame([], CollapseKeyDql::buildKeys(null, null, null));
    }
}
