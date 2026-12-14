<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Social\FeatureUse;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Enum\PlannedTask;
use App\Service\Social\Social\FeatureUse\ProfileImagesInUse;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;

final class ProfileImagesInUseTest extends DbTestCase
{
    use SeedsUsers;

    public function testNamesTheProfileImagesTask(): void
    {
        self::assertSame([PlannedTask::ProfileImages], $this->check()->plannedTasks());
    }

    public function testProfileImagesAreNotInUseWithoutAProfileFeed(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testProfileImagesAreNotInUseForAProfileFeedNobodySubscribesTo(): void
    {
        $this->entityManager->persist(new Feed('https://lemmy.world/feeds/u/nobody.xml'));
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    public function testProfileImagesAreInUseForASubscribedProfileFeedWhosePictureWasNeverChecked(): void
    {
        $feed = new Feed('https://lemmy.world/feeds/u/somebody.xml');
        $this->entityManager->persist($feed);
        $subscriber = $this->user('images@example.test');
        $this->entityManager->persist(new Subscription($subscriber, $feed, new \DateTimeImmutable()));
        $this->entityManager->flush();

        self::assertTrue($this->check()->isInUse());
    }

    private function check(): ProfileImagesInUse
    {
        $check = self::getContainer()->get(ProfileImagesInUse::class);
        self::assertInstanceOf(ProfileImagesInUse::class, $check);

        return $check;
    }
}
