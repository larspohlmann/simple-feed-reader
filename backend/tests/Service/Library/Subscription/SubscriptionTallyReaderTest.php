<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Subscription;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\SourceFormat;
use App\Repository\SubscriptionEntryTally;
use App\Service\Library\Subscription\SubscriptionTallyReader;
use App\Tests\DbTestCase;
use App\Tests\Support\StateMarks;

final class SubscriptionTallyReaderTest extends DbTestCase
{
    public function testReadsUnreadEntryAndSurfaceCountsForTheUser(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('tallies@example.com', $when);
        $this->entityManager->persist($user);
        $feed = new Feed('https://example.com/tallies.xml');
        $this->entityManager->persist($feed);
        $subscription = new Subscription($user, $feed, $when);
        $this->entityManager->persist($subscription);
        $read = $this->entry($feed, 'read');
        $unread = $this->entry($feed, 'unread');
        $state = new EntryState($user, $read);
        $state->hide($when);
        StateMarks::markFavorite($state);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $reader = self::getContainer()->get(SubscriptionTallyReader::class);
        self::assertInstanceOf(SubscriptionTallyReader::class, $reader);
        $tallies = $reader->countTallies($user);

        self::assertSame([$subscription->requireId() => 1], $tallies->unreadCounts);
        self::assertSame(1, $tallies->unreadTotals->allItems);
        self::assertEquals(
            [$subscription->requireId() => new SubscriptionEntryTally(2, $unread->requireId())],
            $tallies->entryTallies,
        );
        self::assertSame(
            ['favorites' => 1, 'kept' => 0, 'viewed' => 0, 'shared' => 0, 'liked' => 0],
            $tallies->flagCounts,
        );
    }

    public function testCarriesTheTagAndNetworkTotalsFromTheirOwnScopes(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('tallies-scopes@example.com', $when);
        $this->entityManager->persist($user);
        $tag = new Tag($user, 'news');
        $this->entityManager->persist($tag);
        $homeFeed = new Feed('social:bluesky:1:home');
        $homeFeed->setSourceFormat(SourceFormat::BLUESKY_API);
        $profileFeed = new Feed('https://bsky.app/profile/alice.bsky.social/rss');
        $subscriptions = [];
        foreach ([$homeFeed, $profileFeed] as $feed) {
            $this->entityManager->persist($feed);
            $subscription = new Subscription($user, $feed, $when);
            $this->entityManager->persist($subscription);
            $subscriptions[] = $subscription;
        }
        $subscriptions[0]->addTag($tag);
        foreach (['home-1', 'home-2'] as $guid) {
            $this->entry($homeFeed, $guid);
        }
        $this->entry($profileFeed, 'profile-1');
        $this->entityManager->flush();

        $reader = self::getContainer()->get(SubscriptionTallyReader::class);
        self::assertInstanceOf(SubscriptionTallyReader::class, $reader);
        $totals = $reader->countTallies($user)->unreadTotals;

        self::assertSame(3, $totals->allItems);
        self::assertSame([$tag->requireId() => 2], $totals->tags);
        self::assertSame(['bluesky' => 3], $totals->networks);
        self::assertSame(['bluesky' => 1], $totals->networkProfiles);
    }

    private function entry(Feed $feed, string $guid): Entry
    {
        $createdAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry($feed, $guid, null, $guid, $createdAt, $createdAt);
        $this->entityManager->persist($entry);

        return $entry;
    }
}
