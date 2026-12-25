<?php

declare(strict_types=1);

namespace App\Service\Operations\Queue\Model;

enum QueueName: string
{
    case FailedMessages = 'failed_messages';
    case RecommendationRuns = 'recommendation_runs';
    case ProfileRuns = 'profile_runs';
    case ImageVerification = 'image_verification';
    case ShareEnrichmentAppView = 'share_enrichment_appview';
    case ShareEnrichmentLinkCards = 'share_enrichment_link_cards';
    case ShareEnrichmentSelfThread = 'share_enrichment_self_thread';
    case Transcripts = 'transcripts';
    case EpubExports = 'epub_exports';
    case DueFeeds = 'due_feeds';
    case TrendingBuilds = 'trending_builds';
    case StoryTitles = 'story_titles';

    public function isOldestAWait(): bool
    {
        return match ($this) {
            self::FailedMessages,
            self::RecommendationRuns,
            self::ProfileRuns,
            self::ShareEnrichmentAppView,
            self::ShareEnrichmentSelfThread => false,
            self::ImageVerification,
            self::ShareEnrichmentLinkCards,
            self::Transcripts,
            self::EpubExports,
            self::DueFeeds,
            self::TrendingBuilds,
            self::StoryTitles => true,
        };
    }
}
