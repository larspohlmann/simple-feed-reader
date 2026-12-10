<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Operations\Worker\SweepSavedSearchMemberships;
use App\Tests\DbTestCase;
use App\Tests\Support\MembershipSweepFactory;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\RecordingSavedSearchMatcher;
use Symfony\Component\Clock\MockClock;

final class SweepSavedSearchMembershipsTest extends DbTestCase
{
    public function testFiringRunsTheSweepAndLogsItsReport(): void
    {
        $logger = new RecordingLogger();
        $sweep = MembershipSweepFactory::fromContainer(
            self::getContainer(),
            $this->entityManager,
            new RecordingSavedSearchMatcher(),
            new MockClock('2026-09-22T10:00:00'),
            $logger,
        );

        (new SweepSavedSearchMemberships($sweep, $logger))->__invoke();

        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0]['level']);
        $report = $logger->records[0]['context']['report'];
        self::assertIsArray($report);
        self::assertTrue($report['caughtUp']);
    }
}
