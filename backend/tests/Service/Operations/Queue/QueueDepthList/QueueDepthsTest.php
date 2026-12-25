<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Queue\QueueDepthList;

use App\Service\Operations\Queue\Model\QueueDepthModel;
use App\Service\Operations\Queue\QueueDepthList\QueueDepths;
use App\Tests\DbTestCase;

final class QueueDepthsTest extends DbTestCase
{
    public function testNoActiveReaderLeavesBothNewBacklogsEmpty(): void
    {
        $byQueue = array_column(
            array_map(
                static fn (QueueDepthModel $depth): array => ['queue' => $depth->queue->value, 'depth' => $depth],
                $this->depths()->all(),
            ),
            'depth',
            'queue',
        );

        self::assertSame(0, $byQueue['trending_builds']->backlog->waiting);
        self::assertNull($byQueue['trending_builds']->backlog->oldestQueuedAt);
        self::assertSame(0, $byQueue['story_titles']->backlog->waiting);
        self::assertNull($byQueue['story_titles']->backlog->oldestQueuedAt);
    }

    public function testAQueueWithoutASourceIsAProgrammingError(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No source for the queue "failed_messages".');

        (new QueueDepths([]))->all();
    }

    private function depths(): QueueDepths
    {
        /** @var QueueDepths $depths */
        $depths = self::getContainer()->get(QueueDepths::class);

        return $depths;
    }
}
