<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\ProfileRun;
use App\Entity\RecommendationRun;
use App\Entity\User;
use App\Enum\ProfileRunTrigger;
use App\Enum\RecommendationEngineKind;
use App\Repository\RunBacklogRepository;
use App\Service\Operations\Queue\Model\QueueName;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;

final class RunBacklogRepositoryTest extends DbTestCase
{
    use SeedsUsers;

    public function testTheRecommendationBacklogCountsPendingAndRunningRuns(): void
    {
        $user = $this->user('backlog@example.com');
        $this->persistRecommendationRun($user, '2026-08-07 09:00:00');
        $running = $this->persistRecommendationRun($user, '2026-08-07 10:00:00');
        $running->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $completed = $this->persistRecommendationRun($user, '2026-08-07 08:00:00');
        $completed->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $completed->complete(new \DateTimeImmutable('2026-08-07 08:05:00'));
        $this->persistRecommendationRun($user, '2026-08-07 07:00:00')
            ->fail('boom', new \DateTimeImmutable('2026-08-07 07:05:00'));
        $this->entityManager->flush();

        $backlog = $this->backlogs()->findBacklog(QueueName::RecommendationRuns);

        self::assertSame(2, $backlog->waiting);
        self::assertSame('2026-08-07 09:00:00', $backlog->oldestQueuedAt?->format('Y-m-d H:i:s'));
    }

    public function testTheProfileBacklogCountsOnlyUnfinishedRuns(): void
    {
        $user = $this->user('profile-backlog@example.com');
        $this->persistProfileRun($user, '2026-10-03 09:00:00');
        $this->persistProfileRun($user, '2026-10-03 08:00:00')
            ->fail('No connection can build your profile.', new \DateTimeImmutable('2026-10-03 08:00:01'));
        $this->entityManager->flush();

        $backlog = $this->backlogs()->findBacklog(QueueName::ProfileRuns);

        self::assertSame(1, $backlog->waiting);
        self::assertSame('2026-10-03 09:00:00', $backlog->oldestQueuedAt?->format('Y-m-d H:i:s'));
    }

    public function testAnotherQueueIsAProgrammingError(): void
    {
        $this->expectException(\LogicException::class);

        $this->backlogs()->findBacklog(QueueName::Transcripts);
    }

    private function persistRecommendationRun(User $user, string $createdAt): RecommendationRun
    {
        $run = new RecommendationRun($user, new \DateTimeImmutable($createdAt));
        $this->entityManager->persist($run);

        return $run;
    }

    private function persistProfileRun(User $user, string $createdAt): ProfileRun
    {
        $run = new ProfileRun($user, ProfileRunTrigger::Manual, new \DateTimeImmutable($createdAt));
        $this->entityManager->persist($run);

        return $run;
    }

    private function backlogs(): RunBacklogRepository
    {
        $backlogs = self::getContainer()->get(RunBacklogRepository::class);
        self::assertInstanceOf(RunBacklogRepository::class, $backlogs);

        return $backlogs;
    }
}
