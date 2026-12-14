<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Queue;

use App\Service\Operations\Queue\Model\QueueDepthModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueDepths;
use App\Tests\DbTestCase;

final class QueueDepthsTest extends DbTestCase
{
    public function testTheNewQueuesAreListed(): void
    {
        $queues = array_map(
            static fn (QueueDepthModel $depth): QueueName => $depth->queue,
            $this->depths()->all(),
        );

        self::assertContains(QueueName::TrendingBuilds, $queues);
        self::assertContains(QueueName::StoryTitles, $queues);
    }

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

    private function depths(): QueueDepths
    {
        /** @var QueueDepths $depths */
        $depths = self::getContainer()->get(QueueDepths::class);

        return $depths;
    }
}
