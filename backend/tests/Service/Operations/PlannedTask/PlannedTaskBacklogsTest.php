<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Service\Operations\PlannedTask\PlannedTaskBacklogs;
use App\Service\Operations\Queue\Model\QueueName;
use PHPUnit\Framework\TestCase;

final class PlannedTaskBacklogsTest extends TestCase
{
    public function testEveryQueueBelongsToExactlyOneTask(): void
    {
        $backlogs = new PlannedTaskBacklogs();
        $owners = [];
        foreach (PlannedTask::cases() as $task) {
            foreach ($backlogs->findQueues($task) as $queue) {
                $owners[$queue->value][] = $task->value;
            }
        }

        foreach (QueueName::cases() as $queue) {
            self::assertCount(1, $owners[$queue->value] ?? [], $queue->value);
        }
    }

    public function testLinkCardsOwnsTheThreeShareEnrichmentQueues(): void
    {
        self::assertSame(
            [
                QueueName::ShareEnrichmentAppView,
                QueueName::ShareEnrichmentLinkCards,
                QueueName::ShareEnrichmentSelfThread,
            ],
            (new PlannedTaskBacklogs())->findQueues(PlannedTask::LinkCards),
        );
    }
}
