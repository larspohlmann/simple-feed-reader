<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule\Model;

use App\Exception\InvalidSelectionException;
use App\Service\Library\Rule\Model\RuleFeedsModel;
use PHPUnit\Framework\TestCase;

final class RuleFeedsModelTest extends TestCase
{
    public function testAllFeedsNamesNone(): void
    {
        $feeds = new RuleFeedsModel(true, []);

        self::assertTrue($feeds->allFeeds);
        self::assertSame([], $feeds->subscriptionIds);
    }

    public function testARestrictionKeepsItsFeeds(): void
    {
        $feeds = new RuleFeedsModel(false, [7, 3]);

        self::assertFalse($feeds->allFeeds);
        self::assertSame([7, 3], $feeds->subscriptionIds);
    }

    public function testARestrictionWithoutAFeedIsRefused(): void
    {
        $this->expectException(InvalidSelectionException::class);

        new RuleFeedsModel(false, []);
    }

    public function testAllFeedsWithAFeedIsRefused(): void
    {
        $this->expectException(InvalidSelectionException::class);

        new RuleFeedsModel(true, [7]);
    }
}
