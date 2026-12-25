<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Queue\QueueBacklogSource;

use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueBacklogSource\QueueBacklogSourceInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class QueueBacklogSourceWiringTest extends KernelTestCase
{
    public function testEveryQueueHasExactlyOneSource(): void
    {
        $sources = self::getContainer()->get('test.queue_backlog_sources');
        self::assertInstanceOf(\Traversable::class, $sources);

        $owners = [];
        foreach ($sources as $source) {
            self::assertInstanceOf(QueueBacklogSourceInterface::class, $source);
            foreach ($source->queues() as $queue) {
                $owners[$queue->value][] = $source::class;
            }
        }

        foreach (QueueName::cases() as $queue) {
            self::assertCount(1, $owners[$queue->value] ?? [], $queue->value);
        }
    }
}
