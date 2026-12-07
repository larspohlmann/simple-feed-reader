<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Operations\Worker\Message\AdvanceRecommendationRuns;
use App\Service\Operations\Worker\Message\BackfillMutedTerms;
use App\Service\Operations\Worker\Message\CompleteQueuedLinkCards;
use App\Service\Operations\Worker\Message\CompleteQueuedTranscripts;
use App\Service\Operations\Worker\Message\PollSocialNotifications;
use App\Service\Operations\Worker\Message\PurgeFailedMessages;
use App\Service\Operations\Worker\Message\RebuildDueTrendingStories;
use App\Service\Operations\Worker\Message\RebuildListPages;
use App\Service\Operations\Worker\Message\RefreshDueFeeds;
use App\Service\Operations\Worker\Message\RefreshPlannerStatistics;
use App\Service\Operations\Worker\Message\RefreshProfileImages;
use App\Service\Operations\Worker\Message\RefreshYourStreamWords;
use App\Service\Operations\Worker\Message\ResolvePendingLinks;
use App\Service\Operations\Worker\Message\RunDueStoryAiTasks;
use App\Service\Operations\Worker\Message\SendDueDigests;
use App\Service\Operations\Worker\Message\StartDueProfileRuns;
use App\Service\Operations\Worker\Message\StartDueRecommendationRuns;
use App\Service\Operations\Worker\Message\SweepSavedSearchMemberships;
use App\Service\Operations\Worker\Message\SweepYourStream;
use App\Service\Operations\Worker\Message\SwitchHiddenProfileFeeds;
use App\Service\Operations\Worker\Message\SyncPrivateFeeds;
use App\Service\Operations\Worker\Message\VerifyPendingImages;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/** The worker container's schedule, consumed by `messenger:consume scheduler_worker`. */
#[AsSchedule('worker')]
final readonly class WorkerSchedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $schedulerStateCache,
    ) {
    }

    /**
     * stateful() is load-bearing: the consumer restarts hourly (--time-limit=3600), and an in-process checkpoint
     * re-anchors every entry at each start, so the daily one would never fire. The pool must outlive var/cache/prod.
     * Every message stays a property-less sweep (a failed copy never goes stale), so one catch-up firing suffices.
     * New entries go last: the checkpoint stores a position in this list, which an insertion would shift.
     */
    public function getSchedule(): Schedule
    {
        return new Schedule()
            ->add(RecurringMessage::every('10 seconds', new AdvanceRecommendationRuns()))
            ->add(RecurringMessage::every('5 minutes', new StartDueRecommendationRuns()))
            ->add(RecurringMessage::every('5 minutes', new RefreshDueFeeds()))
            ->add(RecurringMessage::every('1 day', new PurgeFailedMessages()))
            ->add(RecurringMessage::every('1 hour', new SendDueDigests()))
            ->add(RecurringMessage::every('1 minute', new SweepSavedSearchMemberships()))
            ->add(RecurringMessage::every('1 minute', new VerifyPendingImages()))
            ->add(RecurringMessage::every('5 minutes', new StartDueProfileRuns()))
            ->add(RecurringMessage::every('1 minute', new CompleteQueuedLinkCards()))
            ->add(RecurringMessage::every('10 minutes', new RefreshProfileImages()))
            ->add(RecurringMessage::every('10 minutes', new SyncPrivateFeeds()))
            ->add(RecurringMessage::every('10 minutes', new SwitchHiddenProfileFeeds()))
            ->add(RecurringMessage::every('1 minute', new CompleteQueuedTranscripts()))
            ->add(RecurringMessage::every('5 minutes', new RebuildDueTrendingStories()))
            ->add(RecurringMessage::every('1 minute', new ResolvePendingLinks()))
            ->add(RecurringMessage::every('5 minutes', new PollSocialNotifications()))
            ->add(RecurringMessage::every('5 minutes', new RunDueStoryAiTasks()))
            ->add(RecurringMessage::every('5 minutes', new RefreshYourStreamWords()))
            ->add(RecurringMessage::every('1 minute', new SweepYourStream()))
            ->add(RecurringMessage::every('1 minute', new BackfillMutedTerms()))
            ->add(RecurringMessage::every('1 day', new RefreshPlannerStatistics()))
            ->add(RecurringMessage::every('1 minute', new RebuildListPages()))
            ->stateful($this->schedulerStateCache)
            ->processOnlyLastMissedRun(true);
    }
}
