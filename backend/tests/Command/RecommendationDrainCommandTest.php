<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\RecommendationDrainCommand;
use App\Entity\ProfileRun;
use App\Entity\RecommendationPoolLimits;
use App\Entity\RecommendationRun;
use App\Entity\RecommendationSettings;
use App\Entity\RecommendationSettingsValues;
use App\Entity\User;
use App\Enum\ProfileRunTrigger;
use App\Enum\RecommendationBatchSize;
use App\Enum\RunStatus;
use App\Repository\RecommendationRunRepository;
use App\Service\Curation\Ai\Model\ProviderTimeoutsModel;
use App\Service\Curation\Recommendation\Profile\ProfileRunSweep;
use App\Service\Curation\Recommendation\Run\ProviderCallHeartbeat\SweepStreamHeartbeat;
use App\Service\Curation\Recommendation\Run\RecommendationRunAdvancer;
use App\Service\Curation\Recommendation\Run\RecommendationRunStarter;
use App\Service\Curation\Recommendation\Run\WorkerPresence;
use App\Service\Operations\Worker\WorkerRunSweep;
use App\Tests\DbTestCase;
use App\Tests\Support\LockKeyExpiringBeforeEveryRefreshStore;
use App\Tests\Support\LockLostAfterFirstRefreshStore;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\StubChatClient;
use App\Tests\Support\ThrowingClock;
use App\Tests\Support\TickingClock;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\DoctrineDbalStore;

final class RecommendationDrainCommandTest extends DbTestCase
{
    use SeedsUsers;

    /**
     * With a per-batch ceiling of 10 this packs into two batches, so one sweep cannot finish the run: a one-shot `if`
     * in place of the command's `while` would still pass a single-batch fixture.
     */
    private const int TWO_BATCH_ENTRY_COUNT = 20;

    private RecommendationRunFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = RecommendationRunFixtures::fromContainer(self::getContainer());
    }

    /**
     * Declared first on purpose: the session can only be observed changing until some drain has detached it, so a
     * drain run by an earlier test would hide a command that detaches without being asked.
     */
    public function testWithoutDetachTheSessionOfTheProcessIsKept(): void
    {
        if (!\function_exists('posix_getsid')) {
            self::markTestSkipped('ext-posix is not available.');
        }

        $sessionBefore = posix_getsid(0);

        $this->execute($this->command());

        self::assertSame($sessionBefore, posix_getsid(0));
    }

    /**
     * A two-batch run needs three sweeps (one per batch, consolidation) and a fourth that finds nothing, so reaching
     * completion proves the loop really looped.
     */
    public function testDrainsAnActiveRunToCompletionAndReleasesTheLock(): void
    {
        $user = $this->user('drain-to-completion@example.test');
        $this->seedTwoBatchFixture($user);
        $run = $this->startAndSnapshot($user);
        $this->queueBatchReply($run->getCandidateBatches()[0]);
        $this->queueBatchReply($run->getCandidateBatches()[1]);
        $this->queueCleanConsolidationReply(array_merge(
            $run->getCandidateBatches()[0],
            $run->getCandidateBatches()[1],
        ));

        $exitCode = $this->execute($this->command());

        self::assertSame(Command::SUCCESS, $exitCode);
        $this->entityManager->clear();
        $persisted = $this->runs()->findLatestForUser($user);
        self::assertNotNull($persisted);
        self::assertSame(RunStatus::Completed, $persisted->getStatus());

        // The lock must be free again, or the next spawn could never drain.
        $lock = $this->lockFactory()->createLock(RecommendationDrainCommand::LOCK_NAME);
        self::assertTrue($lock->acquire());
        $lock->release();
    }

    /**
     * Concurrent spawns are by design (start + cron racing); the loser must
     * neither wait nor advance anything -- the winner already owns the work.
     */
    public function testExitsImmediatelyWithoutAdvancingWhenTheLockIsHeld(): void
    {
        $user = $this->user('drain-lock-contention@example.test');
        $this->fixtures->seedSingleBatchFixture($user);
        $this->starter()->start($user);

        $heldByAnotherDrainer = $this->lockFactory()->createLock(RecommendationDrainCommand::LOCK_NAME);
        self::assertTrue($heldByAnotherDrainer->acquire());

        try {
            $exitCode = $this->execute($this->command());
        } finally {
            $heldByAnotherDrainer->release();
        }

        self::assertSame(Command::SUCCESS, $exitCode);
        $this->entityManager->clear();
        $run = $this->runs()->findActiveForUser($user);
        self::assertNotNull($run);
        self::assertSame(RunStatus::Pending, $run->getStatus());
    }

    /** The TickingClock steps an hour per reading, so the first cap check is already past MAX_RUNTIME_SECONDS. */
    public function testStopsAtTheWallClockCapWithTheRunStillActive(): void
    {
        $user = $this->user('drain-wall-cap@example.test');
        $this->fixtures->seedSingleBatchFixture($user);
        $this->starter()->start($user);

        $hourPerReading = new TickingClock(
            new \DateTimeImmutable('2026-08-14 00:00:00'),
            RecommendationDrainCommand::MAX_RUNTIME_SECONDS,
        );
        $exitCode = $this->execute($this->command($hourPerReading));

        self::assertSame(Command::SUCCESS, $exitCode);
        $this->entityManager->clear();
        self::assertNotNull($this->runs()->findActiveForUser($user));
    }

    /**
     * Another drainer's takeover must look like losing acquire(): refresh()'s exception never escapes, the re-bid
     * loses, and the two-batch run is left active, one sweep short.
     */
    public function testHandsOverCleanlyWhenAnotherDrainerHoldsTheLock(): void
    {
        $user = $this->user('drain-lost-lock@example.test');
        $this->seedTwoBatchFixture($user);
        $run = $this->startAndSnapshot($user);
        $this->queueBatchReply($run->getCandidateBatches()[0]);

        $command = $this->commandWithLockStore(
            new LockLostAfterFirstRefreshStore(new DoctrineDbalStore($this->entityManager->getConnection())),
        );

        $exitCode = $this->execute($command);

        self::assertSame(Command::SUCCESS, $exitCode);
        $this->entityManager->clear();
        self::assertNotNull($this->runs()->findActiveForUser($user));
    }

    /** Every refresh in this store lapses the key, so reaching COMPLETED proves the drainer re-bids and keeps going. */
    public function testKeepsDrainingWhenTheLockKeyMerelyExpired(): void
    {
        $user = $this->user('drain-lock-expired@example.test');
        $this->seedTwoBatchFixture($user);
        $run = $this->startAndSnapshot($user);
        $this->queueBatchReply($run->getCandidateBatches()[0]);
        $this->queueBatchReply($run->getCandidateBatches()[1]);
        $this->queueCleanConsolidationReply(array_merge(
            $run->getCandidateBatches()[0],
            $run->getCandidateBatches()[1],
        ));

        $command = $this->commandWithLockStore(
            new LockKeyExpiringBeforeEveryRefreshStore(new DoctrineDbalStore($this->entityManager->getConnection())),
        );

        $exitCode = $this->execute($command);

        self::assertSame(Command::SUCCESS, $exitCode);
        $this->entityManager->clear();
        $persisted = $this->runs()->findLatestForUser($user);
        self::assertNotNull($persisted);
        self::assertSame(RunStatus::Completed, $persisted->getStatus());
    }

    /**
     * A drainer that exits with runs still active must clear its heartbeat, or the run freezes for up to
     * WorkerPresence::FRESH_SECONDS on a worker-less install. The wall cap is the cheapest way to exit like that.
     */
    public function testSurrendersTheWorkerHeartbeatWhenItExitsWithRunsStillActive(): void
    {
        $user = $this->user('drain-heartbeat-surrender@example.test');
        $this->fixtures->seedSingleBatchFixture($user);
        $this->starter()->start($user);

        $hourPerReading = new TickingClock(
            new \DateTimeImmutable('2026-08-14 00:00:00'),
            RecommendationDrainCommand::MAX_RUNTIME_SECONDS,
        );
        $this->execute($this->command($hourPerReading));

        $this->entityManager->clear();
        self::assertNotNull($this->runs()->findActiveForUser($user));
        self::assertFalse($this->presence()->isAnybodyDrivingRecommendationRuns());
    }

    /**
     * Pinned as a relationship: above one standard-profile call, so the usual sweep never lapses, and below a
     * worst-case sweep, because the TTL is also the respawn blackout after a SIGKILL. A lapse is survivable
     * (testKeepsDrainingWhenTheLockKeyMerelyExpired).
     */
    public function testTheLockOutlivesOneProviderCallButNotAWorstCaseSweep(): void
    {
        self::assertGreaterThan(
            ProviderTimeoutsModel::standard()->wallClockSeconds,
            RecommendationDrainCommand::LOCK_TTL_SECONDS,
        );
        self::assertLessThan(
            RecommendationRun::MAX_ATTEMPTS * ProviderTimeoutsModel::standard()->wallClockSeconds,
            RecommendationDrainCommand::LOCK_TTL_SECONDS,
        );
    }

    /**
     * The spawner launches the command with --detach so the child leaves the
     * spawning request's session; an option the command never declared would
     * make every launch die on an unrecognised argument.
     */
    public function testTheDetachOptionIsDeclared(): void
    {
        $definition = (new Command(code: $this->command()))->getDefinition();

        self::assertTrue($definition->hasOption('detach'));
        self::assertFalse($definition->getOption('detach')->acceptValue());
        self::assertFalse($definition->getOption('detach')->isNegatable());
        self::assertFalse($definition->getOption('detach')->getDefault());
    }

    /** The release sits in a `finally`; a clock that throws on its first reading is the cheapest failing drain body. */
    public function testReleasesTheLockEvenWhenTheDrainBodyThrows(): void
    {
        $command = $this->command(new ThrowingClock());

        try {
            $this->execute($command);
            self::fail('The throwing clock must have surfaced.');
        } catch (\RuntimeException $expected) {
            self::assertSame(ThrowingClock::MESSAGE, $expected->getMessage());
        }

        $lock = $this->lockFactory()->createLock(RecommendationDrainCommand::LOCK_NAME);
        self::assertTrue($lock->acquire());
        $lock->release();
    }

    public function testTheDrainerTicksAProfileRunWithNoRecommendationRunActive(): void
    {
        $owner = $this->user('drain-profile@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $profileRun = new ProfileRun($owner, ProfileRunTrigger::Manual, new \DateTimeImmutable('2026-10-03 09:00:00'));
        $this->entityManager->persist($profileRun);
        $this->entityManager->flush();
        $profileRunId = $profileRun->requireId();

        $this->execute($this->command());

        $this->entityManager->clear();
        self::assertSame(
            RunStatus::Completed,
            $this->entityManager->find(ProfileRun::class, $profileRunId)?->getStatus(),
        );
    }

    public function testTheDrainerKeepsDrainingAProfileRunWhoseFirstReplyWasUnusable(): void
    {
        $owner = $this->user('drain-profile-two-ticks@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $this->fixtures->seedFavorites($owner, 'maps', 1);
        $profileRun = new ProfileRun($owner, ProfileRunTrigger::Manual, new \DateTimeImmutable('2026-10-03 09:00:00'));
        $this->entityManager->persist($profileRun);
        $this->entityManager->flush();
        $profileRunId = $profileRun->requireId();
        /** @var StubChatClient $chat */
        $chat = self::getContainer()->get(StubChatClient::class);
        $chat->queueContent('not json');
        $chat->queueContent('{"profile":"Likes maps."}');

        $this->execute($this->command());

        $this->entityManager->clear();
        self::assertSame(
            RunStatus::Completed,
            $this->entityManager->find(ProfileRun::class, $profileRunId)?->getStatus(),
        );
    }

    public function testWithNothingActiveTheDrainerNeverPauses(): void
    {
        $clock = new MockClock('2026-10-03 09:00:00');

        $this->execute($this->command($clock));

        self::assertEquals(new \DateTimeImmutable('2026-10-03 09:00:00'), $clock->now());
    }

    private function execute(RecommendationDrainCommand $command): int
    {
        return (new CommandTester($command))->execute([]);
    }

    private function command(?ClockInterface $clock = null): RecommendationDrainCommand
    {
        return $this->commandWith($this->lockFactory(), $clock);
    }

    private function commandWithLockStore(PersistingStoreInterface $store): RecommendationDrainCommand
    {
        return $this->commandWith(new LockFactory($store));
    }

    private function commandWith(LockFactory $lockFactory, ?ClockInterface $clock = null): RecommendationDrainCommand
    {
        return new RecommendationDrainCommand(
            $lockFactory,
            $this->sweep(),
            $clock ?? new TickingClock(new \DateTimeImmutable('2026-08-14 00:00:00'), 1),
            $this->presence(),
        );
    }

    private function presence(): WorkerPresence
    {
        /** @var WorkerPresence $presence */
        $presence = self::getContainer()->get(WorkerPresence::class);

        return $presence;
    }

    /** Hand-built because the test builds the command itself, so a test clock can replace real sleeping. */
    private function sweep(): WorkerRunSweep
    {
        return new WorkerRunSweep(
            $this->runs(),
            $this->advancer(),
            $this->profileRunSweep(),
            $this->presence(),
            $this->streamHeartbeat($this->presence()),
            $this->entityManager,
            new NullLogger(),
        );
    }

    private function profileRunSweep(): ProfileRunSweep
    {
        /** @var ProfileRunSweep $profileRunSweep */
        $profileRunSweep = self::getContainer()->get(ProfileRunSweep::class);

        return $profileRunSweep;
    }

    private function lockFactory(): LockFactory
    {
        /** @var LockFactory $factory */
        $factory = self::getContainer()->get(LockFactory::class);

        return $factory;
    }

    private function startAndSnapshot(User $user): RecommendationRun
    {
        $this->fixtures->storeProfile($user, 'a distilled profile');
        $this->starter()->start($user);
        $this->advancer()->advance($user);
        $run = $this->runs()->findActiveForUser($user);
        self::assertNotNull($run);

        return $run;
    }

    /**
     * @param list<int> $batchIds
     */
    private function queueBatchReply(array $batchIds): void
    {
        /** @var StubChatClient $client */
        $client = self::getContainer()->get(StubChatClient::class);
        $client->queueContent(json_encode([
            'recommendations' => array_map(
                static fn (int $id, int $index): array => [
                    'id' => $id,
                    'score' => 100 - $index,
                    'reason' => 'irrelevant',
                ],
                $batchIds,
                array_keys($batchIds),
            ),
        ], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<int> $batchIds
     */
    private function queueCleanConsolidationReply(array $batchIds): void
    {
        /** @var StubChatClient $client */
        $client = self::getContainer()->get(StubChatClient::class);
        $client->queueContent(json_encode(
            [
                'recommendations' => array_map(
                    static fn (int $id, int $index): array => [
                        'id' => $id,
                        'score' => 100 - $index,
                        'reason' => 'irrelevant',
                    ],
                    $batchIds,
                    array_keys($batchIds),
                ),
                'duplicates' => [],
            ],
            \JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * A connection ceiling of half the pool caps each batch at 10 candidates,
     * so the 20-candidate pool packs into exactly two batches -- unlike
     * seedSingleBatchFixture, this fixture cannot complete in one provider tick.
     */
    private function seedTwoBatchFixture(User $user): void
    {
        $this->fixtures->seedReadyAiSettings($user);
        $this->fixtures->seedFeedWithEntries($user, self::TWO_BATCH_ENTRY_COUNT);
        $this->fixtures->capBatchesAt($user, intdiv(self::TWO_BATCH_ENTRY_COUNT, 2));

        $settings = new RecommendationSettings($user);
        $settings->update(new RecommendationSettingsValues(
            guidancePrompt: null,
            favoritesCap: RecommendationSettings::DEFAULT_FAVORITES_CAP,
            poolLimits: new RecommendationPoolLimits(
                self::TWO_BATCH_ENTRY_COUNT,
                RecommendationSettings::DEFAULT_LOOKBACK_DAYS,
                RecommendationSettings::DEFAULT_PICKS_LIMIT,
            ),
            contextWindow: null,
            batchSize: RecommendationBatchSize::Medium,
            debugEnabled: false,
        ));
        $this->entityManager->persist($settings);
        $this->entityManager->flush();
    }

    private function runs(): RecommendationRunRepository
    {
        /** @var RecommendationRunRepository $repository */
        $repository = $this->entityManager->getRepository(RecommendationRun::class);

        return $repository;
    }

    private function starter(): RecommendationRunStarter
    {
        /** @var RecommendationRunStarter $starter */
        $starter = self::getContainer()->get(RecommendationRunStarter::class);

        return $starter;
    }

    private function advancer(): RecommendationRunAdvancer
    {
        /** @var RecommendationRunAdvancer $advancer */
        $advancer = self::getContainer()->get(RecommendationRunAdvancer::class);

        return $advancer;
    }
    /** Writes only while a completion streams; StubChatClient answers in one piece, so the mark counts stay put. */
    private function streamHeartbeat(WorkerPresence $presence): SweepStreamHeartbeat
    {
        return new SweepStreamHeartbeat($presence, new MockClock());
    }
}
