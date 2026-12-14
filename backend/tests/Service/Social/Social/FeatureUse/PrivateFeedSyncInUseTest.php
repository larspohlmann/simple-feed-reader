<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Social\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\SocialAccountSyncRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Social\Social\FeatureUse\PrivateFeedSyncInUse;
use App\Tests\DbTestCase;
use App\Tests\Support\ConnectsBlueskyAccounts;
use App\Tests\Support\SeedsUsers;

final class PrivateFeedSyncInUseTest extends DbTestCase
{
    use ConnectsBlueskyAccounts;
    use SeedsUsers;

    public function testNamesThePrivateFeedSyncTask(): void
    {
        self::assertSame([PlannedTask::PrivateFeedSync], $this->check()->plannedTasks());
    }

    public function testPrivateFeedSyncIsNotInUseWithoutAnAccount(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testPrivateFeedSyncIsInUseForAnAccount(): void
    {
        $this->blueskyAccountOf($this->user('sync-use@example.test'));

        self::assertTrue($this->check()->isInUse());
    }

    public function testPrivateFeedSyncIsNotInUseForASuspendedOwner(): void
    {
        $owner = $this->user('sync-suspended@example.test');
        $this->blueskyAccountOf($owner);
        $owner->suspend();
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    private function check(): PrivateFeedSyncInUse
    {
        $syncs = self::getContainer()->get(SocialAccountSyncRepository::class);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(SocialAccountSyncRepository::class, $syncs);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new PrivateFeedSyncInUse($syncs, $clock);
    }
}
