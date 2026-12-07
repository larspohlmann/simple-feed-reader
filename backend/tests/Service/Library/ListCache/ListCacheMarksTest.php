<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

final class ListCacheMarksTest extends RedisListCacheTestCase
{
    public function testDirtyUsersAreTakenOnce(): void
    {
        $marks = $this->buildMarks();
        $marks->markUserDirty(1);
        $marks->markUserDirty(1);
        $marks->markUserDirty(2);

        $taken = $marks->takeDirtyUsers(10);
        sort($taken);

        self::assertSame([1, 2], $taken);
        self::assertSame([], $marks->takeDirtyUsers(10));
    }

    public function testMarkUsersDirtyMarksEveryUserGiven(): void
    {
        $marks = $this->buildMarks();
        $marks->markUsersDirty([]);
        $marks->markUsersDirty([3, 4]);

        $taken = $marks->takeDirtyUsers(10);
        sort($taken);

        self::assertSame([3, 4], $taken);
    }

    public function testContentFlagIsTakenOnce(): void
    {
        $marks = $this->buildMarks();

        self::assertFalse($marks->takeContentChanged());
        $marks->markContentChanged();
        self::assertTrue($marks->takeContentChanged());
        self::assertFalse($marks->takeContentChanged());
    }
}
