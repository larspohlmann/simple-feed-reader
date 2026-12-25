<?php

declare(strict_types=1);

namespace App\Service\Operations\Queue\QueueBacklogSource;

use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueName;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('app.queue_backlog_source')]
interface QueueBacklogSourceInterface
{
    /** @return non-empty-list<QueueName> */
    public function queues(): array;

    public function findBacklog(QueueName $queue): QueueBacklogModel;
}
