<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh;

use App\Repository\DueFeedCriteria;
use App\Repository\FeedRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\EveryFeedTargetModel;
use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueBacklogSource\QueueBacklogSourceInterface;

final readonly class DueFeedBacklog implements QueueBacklogSourceInterface
{
    public function __construct(
        private FeedRepository $feeds,
        private NaiveUtcClock $clock,
    ) {
    }

    public function queues(): array
    {
        return [QueueName::DueFeeds];
    }

    public function findBacklog(QueueName $queue): QueueBacklogModel
    {
        return $this->feeds->dueBacklog(new DueFeedCriteria($this->clock->now(), new EveryFeedTargetModel()));
    }
}
