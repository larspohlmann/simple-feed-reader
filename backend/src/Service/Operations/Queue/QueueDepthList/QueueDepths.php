<?php

declare(strict_types=1);

namespace App\Service\Operations\Queue\QueueDepthList;

use App\Enum\ShareEnrichmentKind;
use App\Repository\DueFeedCriteria;
use App\Repository\EntryTranscriptRepository;
use App\Repository\FailedMessageRepository;
use App\Repository\FeedRepository;
use App\Repository\PendingImageVerificationRepository;
use App\Repository\ProfileRunRepository;
use App\Repository\RecommendationRunRepository;
use App\Repository\ShareEnrichmentBacklogRepository;
use App\Service\Curation\StoryAi\Model\DueWorkModel;
use App\Service\Curation\StoryAi\StoryAiSweep;
use App\Service\Curation\Trending\TrendingRebuild;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\EveryFeedTargetModel;
use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueDepthModel;
use App\Service\Operations\Queue\Model\QueueName;

final readonly class QueueDepths implements QueueDepthListInterface
{
    public function __construct(
        private FailedMessageRepository $failedMessages,
        private RecommendationRunRepository $recommendationRuns,
        private ProfileRunRepository $profileRuns,
        private PendingImageVerificationRepository $pendingImages,
        private ShareEnrichmentBacklogRepository $shareEnrichments,
        private EntryTranscriptRepository $transcripts,
        private FeedRepository $feeds,
        private TrendingRebuild $trendingRebuild,
        private StoryAiSweep $storyAiSweep,
        private NaiveUtcClock $clock,
    ) {
    }

    /** @return list<QueueDepthModel> */
    public function all(): array
    {
        return array_map(
            fn (QueueName $queue): QueueDepthModel => $this->loadBacklog($queue)->named($queue),
            QueueName::cases(),
        );
    }

    private function loadBacklog(QueueName $queue): QueueBacklogModel
    {
        return match ($queue) {
            QueueName::FailedMessages => $this->failedMessages->backlog(),
            QueueName::RecommendationRuns => $this->recommendationRuns->activeBacklog(),
            QueueName::ProfileRuns => $this->profileRuns->activeBacklog(),
            QueueName::ImageVerification => $this->pendingImages->backlog(),
            QueueName::ShareEnrichmentAppView => $this->shareEnrichments->findBacklog(ShareEnrichmentKind::AppView),
            QueueName::ShareEnrichmentLinkCards => $this->shareEnrichments->findBacklog(ShareEnrichmentKind::LinkCards),
            QueueName::ShareEnrichmentSelfThread => $this->shareEnrichments->findBacklog(
                ShareEnrichmentKind::SelfThread,
            ),
            QueueName::Transcripts => $this->transcripts->pendingBacklog(),
            QueueName::DueFeeds => $this->feeds->dueBacklog(
                new DueFeedCriteria($this->clock->now(), new EveryFeedTargetModel()),
            ),
            QueueName::TrendingBuilds => self::buildCountedBacklog($this->trendingRebuild->findDueWork()),
            QueueName::StoryTitles => self::buildCountedBacklog($this->storyAiSweep->findDueWork()),
        };
    }

    private static function buildCountedBacklog(DueWorkModel $work): QueueBacklogModel
    {
        return QueueBacklogModel::counted($work->count, $work->oldestDueSince);
    }
}
