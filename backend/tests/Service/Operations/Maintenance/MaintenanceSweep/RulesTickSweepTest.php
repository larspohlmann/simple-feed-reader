<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Entity\Rule;
use App\Entity\Subscription;
use App\Enum\RuleConditionKind;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Service\Library\Rule\Model\RuleBackfillReportModel;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Rule\RuleLock;
use App\Service\Operations\Maintenance\MaintenanceSweep\RulesTickSweep;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\TickingClock;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class RulesTickSweepTest extends DbTestCase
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
        $this->seedRuleWithOneCandidate();

        $report = $this->sweep($this->clock)->run($this->clock->now()->modify('+1 minute'));

        self::assertTrue($report->caughtUp);
        self::assertSame(1, $report->resultsStored);
    }

    public function testAPastDeadlineStillRunsOneSlice(): void
    {
        $rule = $this->seedRuleNeedingTwoSlices();

        $report = $this->sweep($this->clock)->run($this->clock->now()->modify('-1 second'));

        self::assertSame(1, $report->rulesSwept);
        self::assertFalse($report->caughtUp);
        $this->assertStoppedPartWay($rule);
    }

    public function testTheTickCapsTheBackfillAtTenSecondsOfItsOwnBudget(): void
    {
        $rule = $this->seedRuleNeedingTwoSlices();

        $this->sweep(new TickingClock($this->clock->now(), 11))->run($this->clock->now()->modify('+1 minute'));

        $this->assertStoppedPartWay($rule);
    }

    public function testAnIdleTickReportsNoSweep(): void
    {
        self::assertEquals(RuleBackfillReportModel::none(), $this->sweep($this->clock)->idleReport());
    }

    private function seedRuleWithOneCandidate(): Rule
    {
        return $this->seedRule(1);
    }

    private function seedRuleNeedingTwoSlices(): Rule
    {
        return $this->seedRule(RuleBackfill::BATCH_SIZE + 1);
    }

    private function seedRule(int $candidateCount): Rule
    {
        $feed = $this->persistFeed();
        $user = $this->user('tick-muted@example.com');
        $this->entityManager->persist(new Subscription($user, $feed, $this->clock->now()));
        for ($index = 0; $index < $candidateCount; ++$index) {
            $this->persistEntry($feed, '(g+) x');
        }
        $rule = $this->persistRule($user, RuleConditionKind::Words, '(g+)');
        $rule->startBackfill();
        $rule->fixBackfillCeiling((new RuleCandidateRepository($this->entityManager))->findNewestEntryId());
        $this->entityManager->flush();

        return $rule;
    }

    private function assertStoppedPartWay(Rule $rule): void
    {
        $mark = $this->reloadMark($rule);
        self::assertGreaterThan(0, $mark);
        self::assertLessThan($rule->getBackfillCeilingEntryId(), $mark);
    }

    private function reloadMark(Rule $rule): int
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Rule::class, $rule->requireId());
        self::assertInstanceOf(Rule::class, $reloaded);

        return $reloaded->getMatchedUpToEntryId();
    }

    private function sweep(ClockInterface $clock): RulesTickSweep
    {
        $rules = $this->entityManager->getRepository(Rule::class);
        self::assertInstanceOf(RuleRepository::class, $rules);

        return new RulesTickSweep(
            new RuleBackfill(
                $rules,
                new RuleCandidateRepository($this->entityManager),
                ArrivedEntriesWiring::buildMatcher($this->entityManager, $this->clock),
                ArrivedEntriesWiring::buildRuleActions($this->entityManager, $this->clock),
                new RuleLock(new LockFactory(new InMemoryStore())),
                $this->entityManager,
                $clock,
            ),
            $clock,
        );
    }
}
