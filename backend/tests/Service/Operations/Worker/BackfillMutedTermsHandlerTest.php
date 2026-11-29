<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Entity\MutedTerm;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\MutedTermBackfill;
use App\Service\Operations\Worker\Handler\BackfillMutedTermsHandler;
use App\Service\Operations\Worker\Message\BackfillMutedTerms;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\RecordingLogger;
use Symfony\Component\Clock\MockClock;

final class BackfillMutedTermsHandlerTest extends DbTestCase
{
    public function testFiringRunsTheBackfillAndLogsItsReport(): void
    {
        $clock = new MockClock('2026-11-29 12:00:00');
        $logger = new RecordingLogger();
        $mutedTerms = $this->entityManager->getRepository(MutedTerm::class);
        self::assertInstanceOf(MutedTermRepository::class, $mutedTerms);
        $backfill = new MutedTermBackfill(
            $mutedTerms,
            new MutedTermCandidateRepository($this->entityManager),
            ArrivedEntriesWiring::buildMatcher($this->entityManager, $clock),
            $this->entityManager,
            $clock,
        );

        (new BackfillMutedTermsHandler($backfill, $clock, $logger))->__invoke(new BackfillMutedTerms());

        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0]['level']);
        self::assertSame('Worker muted-term backfill finished.', $logger->records[0]['message']);
        self::assertSame(
            ['termsSwept' => 0, 'candidatesScanned' => 0, 'entriesMuted' => 0, 'caughtUp' => true],
            $logger->records[0]['context']['report'],
        );
    }
}
