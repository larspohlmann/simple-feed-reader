<?php

declare(strict_types=1);

namespace App\Enum;

enum PlannedTask: string
{
    case Refresh = 'refresh';
    case Digests = 'digests';
    case RecommendationRunsStart = 'recommendation_runs_start';
    case ProfileRunsStart = 'profile_runs_start';
    case RecommendationRunsAdvance = 'recommendation_runs_advance';
    case ImageVerification = 'image_verification';
    case LinkCards = 'link_cards';
    case LinkResolutions = 'link_resolutions';
    case Transcripts = 'transcripts';
    case EpubExports = 'epub_exports';
    case ProfileImages = 'profile_images';
    case HiddenProfiles = 'hidden_profiles';
    case SavedSearchMemberships = 'saved_search_memberships';
    case YourStream = 'your_stream';
    case Rules = 'rules';
    case PrivateFeedSync = 'private_feed_sync';
    case NotificationPoll = 'notification_poll';
    case Trending = 'trending';
    case YourStreamWords = 'your_stream_words';
    case StoryAi = 'story_ai';
    case PlannerStatistics = 'planner_statistics';
    case ListPages = 'list_pages';
    case SocialCachePrune = 'social_cache_prune';
    case DigestImagePrune = 'digest_image_prune';
    case FailedMessagePurge = 'failed_message_purge';
    case EntryCleanup = 'entry_cleanup';
    case MaintenanceTick = 'maintenance_tick';

    public function frequencySeconds(): int
    {
        return match ($this) {
            self::RecommendationRunsAdvance => 10,
            self::ImageVerification,
            self::LinkCards,
            self::LinkResolutions,
            self::Transcripts,
            self::EpubExports,
            self::SavedSearchMemberships,
            self::YourStream,
            self::Rules,
            self::ListPages,
            self::Refresh => 60,
            self::RecommendationRunsStart,
            self::ProfileRunsStart,
            self::NotificationPoll,
            self::Trending,
            self::YourStreamWords,
            self::StoryAi,
            self::EntryCleanup => 300,
            self::ProfileImages,
            self::HiddenProfiles,
            self::PrivateFeedSync => 600,
            self::Digests,
            self::SocialCachePrune => 3600,
            self::PlannerStatistics,
            self::DigestImagePrune,
            self::FailedMessagePurge => 86400,
            self::MaintenanceTick => 0,
        };
    }

    public function soleDriver(): ?PlannedTaskDriver
    {
        return match ($this) {
            self::FailedMessagePurge,
            self::EntryCleanup => PlannedTaskDriver::Scheduler,
            self::MaintenanceTick => PlannedTaskDriver::Tick,
            default => null,
        };
    }
}
