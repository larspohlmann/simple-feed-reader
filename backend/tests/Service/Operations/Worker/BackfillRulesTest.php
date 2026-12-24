<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Entity\Rule;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Rule\RuleLock;
use App\Service\Operations\Worker\BackfillRules;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\RecordingLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class BackfillRulesTest extends DbTestCase
{
    public function testFiringRunsTheBackfillAndLogsItsReport(): void
    {
        $clock = new MockClock('2026-11-29 12:00:00');
        $logger = new RecordingLogger();
        $rules = $this->entityManager->getRepository(Rule::class);
        self::assertInstanceOf(RuleRepository::class, $rules);
        $backfill = new RuleBackfill(
            $rules,
            new RuleCandidateRepository($this->entityManager),
            ArrivedEntriesWiring::buildMatcher($this->entityManager, $clock),
            ArrivedEntriesWiring::buildRuleActions($this->entityManager, $clock),
            new RuleLock(new LockFactory(new InMemoryStore())),
            $this->entityManager,
            $clock,
        );

        (new BackfillRules($backfill, $clock, $logger))->__invoke();

        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0]['level']);
        self::assertSame('Worker rule backfill finished.', $logger->records[0]['message']);
        self::assertSame(
            ['rulesSwept' => 0, 'candidatesScanned' => 0, 'resultsStored' => 0, 'caughtUp' => true],
            $logger->records[0]['context']['report'],
        );
    }
}
