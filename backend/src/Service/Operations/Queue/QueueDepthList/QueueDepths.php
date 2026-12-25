<?php

declare(strict_types=1);

namespace App\Service\Operations\Queue\QueueDepthList;

use App\Service\Operations\Queue\Model\QueueDepthModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueBacklogSource\QueueBacklogSourceInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class QueueDepths implements QueueDepthListInterface
{
    /** @param iterable<QueueBacklogSourceInterface> $sources */
    public function __construct(
        #[AutowireIterator('app.queue_backlog_source')]
        private iterable $sources,
    ) {
    }

    /** @return list<QueueDepthModel> */
    public function all(): array
    {
        return array_map(
            fn (QueueName $queue): QueueDepthModel => $this->requireSource($queue)->findBacklog($queue)->named($queue),
            QueueName::cases(),
        );
    }

    private function requireSource(QueueName $queue): QueueBacklogSourceInterface
    {
        foreach ($this->sources as $source) {
            if (\in_array($queue, $source->queues(), true)) {
                return $source;
            }
        }

        throw new \LogicException(\sprintf('No source for the queue "%s".', $queue->value));
    }
}
