<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest\Support;

use App\Service\Outbound\Mail\Digest\Support\ArticleNumbers;
use PHPUnit\Framework\TestCase;

final class ArticleNumbersTest extends TestCase
{
    public function testEntriesWithoutCopyKeysKeepTheirOwnNumber(): void
    {
        self::assertSame([5 => 5, 7 => 7], ArticleNumbers::assign([5 => [], 7 => []]));
    }

    public function testEntriesSharingAKeyTakeTheLowestIdInAnyOrder(): void
    {
        self::assertSame([7 => 5, 5 => 5], ArticleNumbers::assign([7 => ['url:a'], 5 => ['url:a']]));
    }

    public function testGroupsThatTurnOutToShareAKeyAreJoined(): void
    {
        self::assertSame(
            [1 => 1, 2 => 1, 3 => 1],
            ArticleNumbers::assign([1 => ['url:a'], 2 => ['item:b'], 3 => ['url:a', 'item:b']]),
        );
    }

    public function testAKeySharedByEntriesWithFallingIdsGivesAllTheLowest(): void
    {
        self::assertSame(
            [9 => 1, 8 => 1, 1 => 1],
            ArticleNumbers::assign([9 => ['url:a'], 8 => ['url:a'], 1 => ['url:a']]),
        );
    }

    public function testKeysOfDifferentKindsDoNotJoin(): void
    {
        self::assertSame([1 => 1, 2 => 2], ArticleNumbers::assign([1 => ['url:7'], 2 => ['item:7']]));
    }
}
