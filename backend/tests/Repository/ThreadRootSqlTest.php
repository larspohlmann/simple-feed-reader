<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\ThreadRootSql;
use PHPUnit\Framework\TestCase;

final class ThreadRootSqlTest extends TestCase
{
    public function testARootIsAnEntryWithNoParentUnderTheGivenAlias(): void
    {
        self::assertSame('member_entry.parent_id IS NULL', ThreadRootSql::buildRootOnly('member_entry'));
    }
}
