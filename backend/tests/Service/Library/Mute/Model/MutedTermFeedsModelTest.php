<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\Model;

use App\Exception\InvalidSelectionException;
use App\Service\Library\Mute\Model\MutedTermFeedsModel;
use PHPUnit\Framework\TestCase;

final class MutedTermFeedsModelTest extends TestCase
{
    public function testAllFeedsNamesNone(): void
    {
        $feeds = new MutedTermFeedsModel(true, []);

        self::assertTrue($feeds->allFeeds);
        self::assertSame([], $feeds->subscriptionIds);
    }

    public function testARestrictionKeepsItsFeeds(): void
    {
        $feeds = new MutedTermFeedsModel(false, [7, 3]);

        self::assertFalse($feeds->allFeeds);
        self::assertSame([7, 3], $feeds->subscriptionIds);
    }

    public function testARestrictionWithoutAFeedIsRefused(): void
    {
        $this->expectException(InvalidSelectionException::class);

        new MutedTermFeedsModel(false, []);
    }

    public function testAllFeedsWithAFeedIsRefused(): void
    {
        $this->expectException(InvalidSelectionException::class);

        new MutedTermFeedsModel(true, [7]);
    }
}
