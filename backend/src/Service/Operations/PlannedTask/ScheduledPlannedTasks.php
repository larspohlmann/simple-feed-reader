<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Service\Operations\Worker\AdvanceRecommendationRuns;
use App\Service\Operations\Worker\BackfillRules;
use App\Service\Operations\Worker\BuildEpubExports;
use App\Service\Operations\Worker\CleanUpEntries;
use App\Service\Operations\Worker\CompleteQueuedLinkCards;
use App\Service\Operations\Worker\CompleteQueuedTranscripts;
use App\Service\Operations\Worker\PollSocialNotifications;
use App\Service\Operations\Worker\PruneDigestImages;
use App\Service\Operations\Worker\PruneSocialCaches;
use App\Service\Operations\Worker\PurgeFailedMessages;
use App\Service\Operations\Worker\RebuildDueTrendingStories;
use App\Service\Operations\Worker\RebuildListPages;
use App\Service\Operations\Worker\RefreshDueFeeds;
use App\Service\Operations\Worker\RefreshPlannerStatistics;
use App\Service\Operations\Worker\RefreshProfileImages;
use App\Service\Operations\Worker\RefreshYourStreamWords;
use App\Service\Operations\Worker\ResolvePendingLinks;
use App\Service\Operations\Worker\RunDueStoryAiTasks;
use App\Service\Operations\Worker\SendDueDigests;
use App\Service\Operations\Worker\StartDueProfileRuns;
use App\Service\Operations\Worker\StartDueRecommendationRuns;
use App\Service\Operations\Worker\SweepSavedSearchMemberships;
use App\Service\Operations\Worker\SweepYourStream;
use App\Service\Operations\Worker\SwitchHiddenProfileFeeds;
use App\Service\Operations\Worker\SyncPrivateFeeds;
use App\Service\Operations\Worker\VerifyPendingImages;

final readonly class ScheduledPlannedTasks
{
    public function findTask(string $serviceId): ?PlannedTask
    {
        return match ($serviceId) {
            RefreshDueFeeds::class => PlannedTask::Refresh,
            SendDueDigests::class => PlannedTask::Digests,
            StartDueRecommendationRuns::class => PlannedTask::RecommendationRunsStart,
            StartDueProfileRuns::class => PlannedTask::ProfileRunsStart,
            AdvanceRecommendationRuns::class => PlannedTask::RecommendationRunsAdvance,
            VerifyPendingImages::class => PlannedTask::ImageVerification,
            CompleteQueuedLinkCards::class => PlannedTask::LinkCards,
            ResolvePendingLinks::class => PlannedTask::LinkResolutions,
            CompleteQueuedTranscripts::class => PlannedTask::Transcripts,
            BuildEpubExports::class => PlannedTask::EpubExports,
            RefreshProfileImages::class => PlannedTask::ProfileImages,
            SwitchHiddenProfileFeeds::class => PlannedTask::HiddenProfiles,
            SweepSavedSearchMemberships::class => PlannedTask::SavedSearchMemberships,
            SweepYourStream::class => PlannedTask::YourStream,
            BackfillRules::class => PlannedTask::Rules,
            SyncPrivateFeeds::class => PlannedTask::PrivateFeedSync,
            PollSocialNotifications::class => PlannedTask::NotificationPoll,
            RebuildDueTrendingStories::class => PlannedTask::Trending,
            RefreshYourStreamWords::class => PlannedTask::YourStreamWords,
            RunDueStoryAiTasks::class => PlannedTask::StoryAi,
            RefreshPlannerStatistics::class => PlannedTask::PlannerStatistics,
            RebuildListPages::class => PlannedTask::ListPages,
            PruneSocialCaches::class => PlannedTask::SocialCachePrune,
            PruneDigestImages::class => PlannedTask::DigestImagePrune,
            PurgeFailedMessages::class => PlannedTask::FailedMessagePurge,
            CleanUpEntries::class => PlannedTask::EntryCleanup,
            default => null,
        };
    }
}
