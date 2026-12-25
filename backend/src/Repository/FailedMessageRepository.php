<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueBacklogSource\QueueBacklogSourceInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;

/** The failure transport's table, which `auto_setup` creates only on the first failed delivery. */
final readonly class FailedMessageRepository implements QueueBacklogSourceInterface
{
    private const string FAILURE_QUEUE = 'failed';

    public function __construct(private Connection $connection)
    {
    }

    public function deleteFailedBefore(\DateTimeImmutable $cutoff): int
    {
        try {
            return (int) $this->connection->executeStatement(
                'DELETE FROM messenger_messages WHERE queue_name = :queue AND created_at < :cutoff',
                ['queue' => self::FAILURE_QUEUE, 'cutoff' => $cutoff->format('Y-m-d H:i:s')],
            );
        } catch (TableNotFoundException) {
            return 0;
        }
    }

    public function queues(): array
    {
        return [QueueName::FailedMessages];
    }

    public function findBacklog(QueueName $queue): QueueBacklogModel
    {
        try {
            /** @var array{waiting: int|string, oldest: ?string} $row */
            $row = $this->connection->fetchAssociative(
                'SELECT COUNT(*) AS waiting, MIN(created_at) AS oldest '
                . 'FROM messenger_messages WHERE queue_name = :queue',
                ['queue' => self::FAILURE_QUEUE],
            );
        } catch (TableNotFoundException) {
            return QueueBacklogModel::none();
        }

        return QueueBacklogModel::fromAggregate($row['waiting'], $row['oldest']);
    }
}
