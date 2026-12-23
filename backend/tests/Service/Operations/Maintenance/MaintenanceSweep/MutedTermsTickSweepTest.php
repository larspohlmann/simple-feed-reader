<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Enum\MutedTermKind;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\Model\MutedTermBackfillReportModel;
use App\Service\Library\Mute\MutedTermBackfill;
use App\Service\Library\Mute\MutedTermLock;
use App\Service\Operations\Maintenance\MaintenanceSweep\MutedTermsTickSweep;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\TickingClock;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class MutedTermsTickSweepTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new MockClock('2026-11-29 12:00:00', 'UTC');
    }

    public function testBackfillsWithinTheDeadline(): void
    {
        $this->seedTermWithCeiling(1);

        $report = $this->sweep($this->clock)->run($this->clock->now()->modify('+1 minute'));

        self::assertTrue($report->caughtUp);
        self::assertSame(1, $report->entriesMuted);
    }

    public function testAPastDeadlineStillRunsOneSlice(): void
    {
        $term = $this->seedTermWithCeiling(5000);

        $report = $this->sweep($this->clock)->run($this->clock->now()->modify('-1 second'));

        self::assertSame(1, $report->termsSwept);
        self::assertFalse($report->caughtUp);
        self::assertSame(MutedTermBackfill::ID_SPAN, $this->reloadMark($term));
    }

    public function testTheTickCapsTheBackfillAtTenSecondsOfItsOwnBudget(): void
    {
        $term = $this->seedTermWithCeiling(5000);

        $this->sweep(new TickingClock($this->clock->now(), 11))->run($this->clock->now()->modify('+1 minute'));

        self::assertSame(MutedTermBackfill::ID_SPAN, $this->reloadMark($term));
    }

    public function testAnIdleTickReportsNoSweep(): void
    {
        self::assertEquals(MutedTermBackfillReportModel::none(), $this->sweep($this->clock)->idleReport());
    }

    private function seedTermWithCeiling(int $ceiling): MutedTerm
    {
        $feed = $this->persistFeed();
        $user = $this->user('tick-muted@example.com');
        $this->entityManager->persist(new Subscription($user, $feed, $this->clock->now()));
        $this->persistEntry($feed, '(g+) x');
        $term = $this->persistMutedTerm($user, MutedTermKind::Words, '(g+)');
        $newestEntryId = (new MutedTermCandidateRepository($this->entityManager))->findNewestEntryId();
        $term->startBackfillUpTo(max($ceiling, $newestEntryId));
        $this->entityManager->flush();

        return $term;
    }

    private function reloadMark(MutedTerm $term): int
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(MutedTerm::class, $term->requireId());
        self::assertInstanceOf(MutedTerm::class, $reloaded);

        return $reloaded->getMatchedUpToEntryId();
    }

    private function sweep(ClockInterface $clock): MutedTermsTickSweep
    {
        $mutedTerms = $this->entityManager->getRepository(MutedTerm::class);
        self::assertInstanceOf(MutedTermRepository::class, $mutedTerms);
        $mutedEntries = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);

        return new MutedTermsTickSweep(
            new MutedTermBackfill(
                $mutedTerms,
                $mutedEntries,
                new MutedTermCandidateRepository($this->entityManager),
                ArrivedEntriesWiring::buildMatcher($this->entityManager, $this->clock),
                new MutedTermLock(new LockFactory(new InMemoryStore())),
                $this->entityManager,
                $clock,
            ),
            $clock,
        );
    }
}
