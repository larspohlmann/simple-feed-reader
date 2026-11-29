<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Subscription\Pass;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Service\Library\Subscription\Model\BulkSkipReason;
use App\Service\Library\Subscription\Pass\BulkSubscribeBatch;
use App\Service\Library\Subscription\Pass\BulkSubscribePositions;
use App\Service\Library\Subscription\Pass\BulkSubscribeTagTree;
use PHPUnit\Framework\TestCase;

final class BulkSubscribeBatchTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = new User('batch@example.com', new \DateTimeImmutable('2026-07-01 00:00:00'));
    }

    public function testEachSkipIsCountedInItsOwnField(): void
    {
        $batch = $this->batch(5);

        $batch->countSkipped(BulkSkipReason::Invalid);
        $batch->countSkipped(BulkSkipReason::AlreadySubscribed);
        $batch->countSkipped(BulkSkipReason::AlreadySubscribed);
        $batch->countSkipped(BulkSkipReason::OverLimit);

        self::assertSame(1, $batch->result()->invalid);
        self::assertSame(2, $batch->result()->alreadySubscribed);
        self::assertSame(1, $batch->result()->skippedOverLimit);
        self::assertSame(0, $batch->result()->imported);
    }

    public function testASubscriptionIsRememberedByUrlAndTakesRoom(): void
    {
        $batch = $this->batch(1);
        $url = 'https://a.example.com/rss.xml';

        self::assertFalse($batch->isFull());
        $batch->recordSubscribed($url, $this->subscription($url));

        self::assertTrue($batch->hasSubscribed($url));
        self::assertFalse($batch->hasSubscribed('https://b.example.com/rss.xml'));
        self::assertTrue($batch->isFull());
        self::assertSame(1, $batch->result()->imported);
    }

    public function testOnlyTheStoredFeedsAreListedOnceEach(): void
    {
        $batch = $this->batch(5);
        $stored = new Feed('https://stored.example.com/rss.xml');
        (new \ReflectionProperty($stored, 'id'))->setValue($stored, 7);

        $batch->rememberStoredFeed($stored);
        $batch->rememberStoredFeed($stored);

        self::assertSame([7], $batch->storedFeedIds());
        self::assertSame([], $this->batch(5)->storedFeedIds());
    }

    public function testATagCreatedHereIsReportedWithTheResult(): void
    {
        $batch = $this->batch(5);
        $tag = new Tag($this->user, 'Tag');

        $batch->rememberNewTag('Tag', $tag);

        self::assertSame($tag, $batch->tagNamed('tag'));
        self::assertSame([$tag], $batch->result()->tagsCreated);
    }

    public function testNoRoomLeftIsFull(): void
    {
        self::assertTrue($this->batch(0)->isFull());
        self::assertTrue($this->batch(-1)->isFull());
    }

    public function testATagIsFoundByItsNameInAnyCase(): void
    {
        $batch = $this->batch(5);
        $tag = new Tag($this->user, 'Technology');

        $batch->rememberTag('Technology', $tag);

        self::assertSame($tag, $batch->tagNamed('TECHNOLOGY'));
        self::assertNull($batch->tagNamed('Science'));
    }

    public function testATagNameIsMatchedInAnyCaseBeyondAscii(): void
    {
        $batch = $this->batch(5);
        $tag = new Tag($this->user, 'Ärger');

        $batch->rememberTag('Ärger', $tag);

        self::assertSame($tag, $batch->tagNamed('ÄRGER'));
    }

    private function batch(int $room): BulkSubscribeBatch
    {
        return new BulkSubscribeBatch(
            $this->user,
            $room,
            new BulkSubscribePositions(0, 0),
            new BulkSubscribeTagTree([]),
            static function (): void {
            },
        );
    }

    private function subscription(string $url): Subscription
    {
        return new Subscription($this->user, new Feed($url), new \DateTimeImmutable('2026-07-01 00:00:00'));
    }
}
