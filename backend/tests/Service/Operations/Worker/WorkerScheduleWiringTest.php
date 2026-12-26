<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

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
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

/** Pins what the container wires, so a refactor cannot silently drop a task or change its cadence. */
final class WorkerScheduleWiringTest extends KernelTestCase
{
    public function testTheWorkerScheduleCarriesTheDecidedTasksInAPersistentPool(): void
    {
        self::bootKernel();
        $recurringMessages = self::workerSchedule()->getRecurringMessages();

        self::assertCount(26, $recurringMessages);
        $cadences = [];
        foreach ($recurringMessages as $recurring) {
            $cadences[self::taskOf($recurring)] = (string) $recurring->getTrigger();
        }

        self::assertEquals([
            AdvanceRecommendationRuns::class => 'every 10 seconds',
            BackfillRules::class => 'every 1 minute',
            BuildEpubExports::class => 'every 1 minute',
            CleanUpEntries::class => 'every 5 minutes',
            CompleteQueuedLinkCards::class => 'every 1 minute',
            CompleteQueuedTranscripts::class => 'every 1 minute',
            PollSocialNotifications::class => 'every 5 minutes',
            PruneDigestImages::class => 'every 1 day',
            PruneSocialCaches::class => 'every 1 hour',
            PurgeFailedMessages::class => 'every 1 day',
            RebuildDueTrendingStories::class => 'every 5 minutes',
            RebuildListPages::class => 'every 1 minute',
            RefreshDueFeeds::class => 'every 1 minute',
            RefreshPlannerStatistics::class => 'every 1 day',
            RefreshProfileImages::class => 'every 10 minutes',
            RefreshYourStreamWords::class => 'every 5 minutes',
            ResolvePendingLinks::class => 'every 1 minute',
            RunDueStoryAiTasks::class => 'every 5 minutes',
            SendDueDigests::class => 'every 1 hour',
            StartDueProfileRuns::class => 'every 5 minutes',
            StartDueRecommendationRuns::class => 'every 5 minutes',
            SweepSavedSearchMemberships::class => 'every 1 minute',
            SweepYourStream::class => 'every 1 minute',
            SwitchHiddenProfileFeeds::class => 'every 10 minutes',
            SyncPrivateFeeds::class => 'every 10 minutes',
            VerifyPendingImages::class => 'every 1 minute',
        ], $cadences);
        // Without a persistent pool the daily task never fires: an in-process checkpoint re-anchors at each restart.
        self::assertSame(self::getContainer()->get('scheduler.state.cache'), self::workerSchedule()->getState());
    }

    /**
     * The behavioural proof, through the real MessageGenerator: `debug:scheduler` never calls continue(), so it
     * cannot show this. Each hourly consumer restart is a new generator over one shared pool.
     */
    public function testTheDailyEntryFiresAcrossHourlyConsumerRestarts(): void
    {
        self::bootKernel();
        $schedule = self::workerSchedule()->stateful(new ArrayAdapter());
        $clock = new MockClock('2026-08-07 00:00:00');
        $purgesYielded = 0;

        // 25 hourly consumer generations: strictly more than the 24 h the
        // daily task waits for, and every one of them a fresh process.
        for ($hour = 0; $hour < 25; $hour++) {
            $generator = new MessageGenerator($schedule, 'worker', $clock);
            foreach ($generator->getMessages() as $message) {
                $purgesYielded += self::isCallTo($message, PurgeFailedMessages::class) ? 1 : 0;
            }
            $clock->modify('+1 hour');
        }

        self::assertSame(1, $purgesYielded);
    }

    /** A consumer that was down owes the ten-second task 360 firings; every task is a sweep, so each fires once. */
    public function testDowntimeIsCaughtUpWithOneFiringPerEntryRatherThanEveryMissedOne(): void
    {
        self::bootKernel();
        $schedule = self::workerSchedule()->stateful(new ArrayAdapter());
        $clock = new MockClock('2026-08-07 00:00:00');

        iterator_to_array((new MessageGenerator($schedule, 'worker', $clock))->getMessages(), false);

        // Not a whole multiple of ten seconds, so the resumed generator has
        // 360 missed occurrences behind it and none exactly due now.
        $clock->modify('+1 hour +7 seconds');
        $afterDowntime = iterator_to_array((new MessageGenerator($schedule, 'worker', $clock))->getMessages(), false);

        $sweeps = array_filter(
            $afterDowntime,
            static fn (object $message): bool => self::isCallTo($message, AdvanceRecommendationRuns::class),
        );
        self::assertCount(1, $sweeps);
    }

    public function testARefreshFiringThatOverrunsItsMinuteIsFollowedByOneCatchUp(): void
    {
        self::bootKernel();
        $schedule = self::workerSchedule()->stateful(new ArrayAdapter());
        $clock = new MockClock('2026-08-07 00:00:00');

        iterator_to_array((new MessageGenerator($schedule, 'worker', $clock))->getMessages(), false);

        $clock->modify('+3 minutes 30 seconds');
        $secondGeneration = iterator_to_array(
            (new MessageGenerator($schedule, 'worker', $clock))->getMessages(),
            false,
        );

        $refreshes = array_filter(
            $secondGeneration,
            static fn (object $message): bool => self::isCallTo($message, RefreshDueFeeds::class),
        );
        self::assertCount(1, $refreshes);
    }

    private static function workerSchedule(): Schedule
    {
        $schedule = self::getContainer()->get('scheduler.provider.worker');
        self::assertInstanceOf(Schedule::class, $schedule);

        return $schedule;
    }

    private static function isCallTo(object $message, string $serviceId): bool
    {
        return $message instanceof ServiceCallMessage && $serviceId === $message->getServiceId();
    }

    private static function taskOf(RecurringMessage $recurring): string
    {
        $context = new MessageContext(
            'worker',
            $recurring->getId(),
            $recurring->getTrigger(),
            new \DateTimeImmutable(),
        );
        $messages = iterator_to_array($recurring->getProvider()->getMessages($context));
        $message = $messages[0];
        self::assertInstanceOf(ServiceCallMessage::class, $message);
        self::assertSame('__invoke', $message->getMethod());
        self::assertSame([], $message->getArguments());

        return $message->getServiceId();
    }
}
