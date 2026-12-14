<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\FeatureUse;

use App\Entity\ReadingSettings;
use App\Entity\User;
use App\Enum\PlannedTask;
use App\Repository\UserRepository;
use App\Service\Curation\Trending\FeatureUse\TrendingInUse;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;

final class TrendingInUseTest extends DbTestCase
{
    use SeedsUsers;

    public function testNamesTheTrendingTask(): void
    {
        self::assertSame([PlannedTask::Trending], $this->check()->plannedTasks());
    }

    public function testTrendingIsNotInUseWithoutAReader(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testTrendingIsInUseForAReaderWithoutSettings(): void
    {
        $reader = $this->readerLoggedInDaysAgo(0);
        $this->entityManager
            ->createQuery('DELETE FROM ' . ReadingSettings::class . ' settings WHERE settings.user = :user')
            ->setParameter('user', $reader)
            ->execute();

        self::assertTrue($this->check()->isInUse());
    }

    public function testTrendingIsNotInUseWhenEveryReaderSwitchedItOff(): void
    {
        $reader = $this->readerLoggedInDaysAgo(0);
        $this->entityManager->getRepository(ReadingSettings::class)->find($reader)?->setTrendingEnabled(false);
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    public function testTrendingIsNotInUseForAReaderWhoLeftLongAgo(): void
    {
        $this->readerLoggedInDaysAgo(UserRepository::TRENDING_ACTIVE_DAYS + 1);

        self::assertFalse($this->check()->isInUse());
    }

    private function readerLoggedInDaysAgo(int $days): User
    {
        $reader = $this->user('reader@example.com');
        $reader->setLastLoginAt(new \DateTimeImmutable(\sprintf('-%d days', $days)));
        $this->entityManager->flush();

        return $reader;
    }

    private function check(): TrendingInUse
    {
        $users = self::getContainer()->get(UserRepository::class);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new TrendingInUse($users, $clock);
    }
}
