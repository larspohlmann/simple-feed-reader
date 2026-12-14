<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky\FeatureUse;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Enum\PlannedTask;
use App\Enum\SourceFormat;
use App\Repository\RefusedProfileSubscriptionRepository;
use App\Service\Social\Bluesky\FeatureUse\HiddenProfilesInUse;
use App\Tests\DbTestCase;
use App\Tests\Support\ConnectsBlueskyAccounts;
use App\Tests\Support\SeedsUsers;

final class HiddenProfilesInUseTest extends DbTestCase
{
    use ConnectsBlueskyAccounts;
    use SeedsUsers;

    private const string PROFILE = 'https://bsky.app/profile/did:plc:rusty/rss';

    public function testNamesTheHiddenProfilesTask(): void
    {
        self::assertSame([PlannedTask::HiddenProfiles], $this->check()->plannedTasks());
    }

    public function testHiddenProfilesAreNotInUseWithoutARefusedProfileFeed(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testHiddenProfilesAreInUseForASubscriberWithAnAccountOnARefusedProfileFeed(): void
    {
        $user = $this->user('hidden@example.test');
        $this->blueskyAccountOf($user);
        $now = new \DateTimeImmutable();
        $feed = new Feed(self::PROFILE);
        $feed->setSourceFormat(SourceFormat::XML);
        $feed->recordFailedFetch($now, self::PROFILE . ': HTTP 403', 60);
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, $now));
        $this->entityManager->flush();

        self::assertTrue($this->check()->isInUse());
    }

    private function check(): HiddenProfilesInUse
    {
        $subscriptions = self::getContainer()->get(RefusedProfileSubscriptionRepository::class);
        self::assertInstanceOf(RefusedProfileSubscriptionRepository::class, $subscriptions);

        return new HiddenProfilesInUse($subscriptions);
    }
}
