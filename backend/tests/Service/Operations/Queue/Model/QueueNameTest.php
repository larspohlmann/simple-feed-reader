<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Queue\Model;

use App\Service\Operations\Queue\Model\QueueName;
use PHPUnit\Framework\TestCase;

final class QueueNameTest extends TestCase
{
    public function testOnlyKeptInProgressAndPostWaitingQueuesHaveAnOldestThatIsNoWait(): void
    {
        $noWait = array_values(array_filter(
            QueueName::cases(),
            static fn (QueueName $queue): bool => !$queue->isOldestAWait(),
        ));

        self::assertSame(
            [
                QueueName::FailedMessages,
                QueueName::RecommendationRuns,
                QueueName::ProfileRuns,
                QueueName::ShareEnrichmentAppView,
                QueueName::ShareEnrichmentSelfThread,
                QueueName::EpubExports,
            ],
            $noWait,
        );
    }
}
