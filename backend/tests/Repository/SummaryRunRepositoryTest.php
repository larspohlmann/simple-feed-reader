<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\SummaryRun;
use App\Entity\User;
use App\Repository\SummaryRunRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\SeedsUsers;

final class SummaryRunRepositoryTest extends DbTestCase
{
    use SeedsUsers;

    public function testTheNewestRunsAreTheAccountsOwnUpToTheLimit(): void
    {
        $owner = $this->user('summary-runs-newest@example.test');
        $this->summaryRun($owner);
        $second = $this->summaryRun($owner);
        $third = $this->summaryRun($owner);
        $this->summaryRun($this->user('summary-runs-newest-other@example.test'));

        self::assertSame([$third, $second], $this->summaryRuns()->findNewestForUser($owner, 2));
    }

    public function testTheNewestIdsStopAtTheLimit(): void
    {
        $owner = $this->user('summary-runs-ids@example.test');
        $this->summaryRun($owner);
        $second = $this->summaryRun($owner);
        $third = $this->summaryRun($owner);

        self::assertSame(
            [$third->requireId(), $second->requireId()],
            $this->summaryRuns()->findNewestIdsForUser($owner, 2),
        );
    }

    private function summaryRun(User $owner): SummaryRun
    {
        $createdAt = new \DateTimeImmutable('2026-10-03 09:00:00');
        $target = OpenedPages::storeTarget($this->entityManager, $owner, $createdAt);
        $summaryRun = new SummaryRun($owner, $target, $createdAt);
        $this->entityManager->persist($summaryRun);
        $this->entityManager->flush();

        return $summaryRun;
    }

    private function summaryRuns(): SummaryRunRepository
    {
        /** @var SummaryRunRepository $summaryRuns */
        $summaryRuns = $this->entityManager->getRepository(SummaryRun::class);

        return $summaryRuns;
    }
}
