<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class AllowListTest extends TestCase
{
    public function testTheShippedListAllowsNothingItDoesNotName(): void
    {
        self::assertFalse((new AllowList())->isAllowed('RetentionRepository::feedIdsOverCap', 'full-scan'));
    }

    public function testTheShippedListAllowsThePruneSweepsScanOnly(): void
    {
        $allowList = new AllowList();

        self::assertTrue($allowList->isAllowed('SharedLinkRepository::sweepUnreferenced', 'full-scan'));
        self::assertFalse($allowList->isAllowed('SharedLinkRepository::sweepUnreferenced', 'filesort'));
    }

    public function testAnEntryAllowsExactlyItsOriginAndRule(): void
    {
        $allowList = new AllowList([
            [
                'origin' => 'RetentionRepository::feedIdsOverCap',
                'rule' => 'full-scan',
                'reason' => 'inherent',
                'issue' => '#2755',
            ],
        ]);

        self::assertTrue($allowList->isAllowed('RetentionRepository::feedIdsOverCap', 'full-scan'));
        self::assertFalse($allowList->isAllowed('RetentionRepository::feedIdsOverCap', 'filesort'));
        self::assertFalse($allowList->isAllowed('Other::method', 'full-scan'));
    }
}
