<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Notification\FeatureUse;

use App\Entity\User;
use App\Enum\PlannedTask;
use App\Repository\SocialNotificationPollRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Social\Notification\FeatureUse\NotificationPollInUse;
use App\Tests\DbTestCase;
use App\Tests\Support\ConnectsBlueskyAccounts;
use App\Tests\Support\SeedsUsers;

final class NotificationPollInUseTest extends DbTestCase
{
    use ConnectsBlueskyAccounts;
    use SeedsUsers;

    public function testNamesTheNotificationPollTask(): void
    {
        self::assertSame([PlannedTask::NotificationPoll], $this->check()->plannedTasks());
    }

    public function testNotificationPollIsNotInUseWithoutAnAccount(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testNotificationPollIsInUseForAConnectedAccount(): void
    {
        $this->blueskyAccountOf($this->user('poll-use@example.test'));

        self::assertTrue($this->check()->isInUse());
    }

    public function testNotificationPollIsNotInUseForAnAccountThatNeedsAReconnect(): void
    {
        $this->blueskyAccountOf($this->user('poll-reconnect@example.test'))->markNeedsReconnect();
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotificationPollIsNotInUseForASuspendedOwner(): void
    {
        $owner = $this->user('poll-suspended@example.test');
        $this->blueskyAccountOf($owner);
        $this->suspend($owner);

        self::assertFalse($this->check()->isInUse());
    }

    private function suspend(User $owner): void
    {
        $owner->suspend();
        $this->entityManager->flush();
    }

    private function check(): NotificationPollInUse
    {
        $polls = self::getContainer()->get(SocialNotificationPollRepository::class);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(SocialNotificationPollRepository::class, $polls);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new NotificationPollInUse($polls, $clock);
    }
}
