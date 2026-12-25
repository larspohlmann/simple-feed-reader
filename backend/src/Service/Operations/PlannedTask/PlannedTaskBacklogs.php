<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Service\Operations\Queue\Model\QueueName;

final readonly class PlannedTaskBacklogs
{
    /** @return list<QueueName> */
    public function findQueues(PlannedTask $task): array
    {
        return match ($task) {
            PlannedTask::Refresh => [QueueName::DueFeeds],
            PlannedTask::Transcripts => [QueueName::Transcripts],
            PlannedTask::EpubExports => [QueueName::EpubExports],
            PlannedTask::ImageVerification => [QueueName::ImageVerification],
            PlannedTask::LinkCards => [
                QueueName::ShareEnrichmentAppView,
                QueueName::ShareEnrichmentLinkCards,
                QueueName::ShareEnrichmentSelfThread,
            ],
            PlannedTask::RecommendationRunsAdvance => [QueueName::RecommendationRuns, QueueName::ProfileRuns],
            PlannedTask::FailedMessagePurge => [QueueName::FailedMessages],
            PlannedTask::Trending => [QueueName::TrendingBuilds],
            PlannedTask::StoryAi => [QueueName::StoryTitles],
            default => [],
        };
    }
}
