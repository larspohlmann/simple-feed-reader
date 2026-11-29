<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\MutedEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Clock\MockClock;

final class MutedEntryMatcherTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private MutedEntryMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->matcher = ArrivedEntriesWiring::buildMatcher($this->entityManager, new MockClock('2026-11-29 12:00:00'));
    }

    public function testArrivalMutesForEachSubscriberByTheirOwnTerms(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->subscribedUser('bob@example.com', $feed);
        $term = $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        $muted = $this->matcher->matchArrived([$entry]);

        self::assertSame([$entry->requireId()], $muted);
        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $term->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testArrivalTakesTheLowestIdMatchingTermAsTheReason(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $first = $this->persistMutedTerm($alice, MutedTermKind::Words, 'tablet');
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) tablet');

        $this->matcher->matchArrived([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $first->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testAnAccountTermMutesAMastodonPostByItsAuthor(): void
    {
        $feed = $this->persistFeed(NetworkFeedSubscriptions::MASTODON_PROFILE);
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $term = $this->persistMutedTerm($alice, MutedTermKind::Account, '@troll');
        $entry = $this->persistEntry($feed, 'Hello', 'https://mastodon.social/@troll');

        $this->matcher->matchArrived([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $term->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testAnAccountTermNeverMutesAnRssEntry(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Account, '@troll');
        $entry = $this->persistEntry($feed, 'Hello', 'https://mastodon.social/@troll');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
        self::assertSame([], $this->findMutedRows());
    }

    public function testRematchUnmutesAnEntryWhoseTextNoLongerMatches(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');
        $this->matcher->matchArrived([$entry]);
        $entry->setHeadline(Headline::fromFeed('Neues'));
        $this->entityManager->flush();

        $this->matcher->rematch([$entry]);

        self::assertSame([], $this->findMutedRows());
    }

    public function testMatchForUserLeavesOtherSubscribersAlone(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $bob = $this->subscribedUser('bob@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $bobsTerm = $this->persistMutedTerm($bob, MutedTermKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        self::assertSame(1, $this->matcher->matchForUser($bob->requireId(), [$entry]));

        self::assertSame([[$bob->requireId(), $entry->requireId(), $bobsTerm->requireId()]], $this->findMutedRows());
    }

    public function testMatchTermWritesOnlyTheEntriesThatTermMatches(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $term = $this->persistMutedTerm($alice, MutedTermKind::Words, 'tablet');
        $matching = $this->persistEntry($feed, 'A tablet');
        $other = $this->persistEntry($feed, 'A phone');

        self::assertSame(1, $this->matcher->matchTerm(
            MutedTermModel::fromTerm($term),
            [$matching, $other],
        ));

        self::assertSame([[$alice->requireId(), $matching->requireId(), $term->requireId()]], $this->findMutedRows());
    }

    /** FeedNetworkListener classifies a feed by its address as it is persisted. */
    private function persistFeed(string $url = NetworkFeedSubscriptions::PLAIN): Feed
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    private function subscribedUser(string $email, Feed $feed): User
    {
        $user = $this->user($email);
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 00:00:00')));
        $this->entityManager->flush();

        return $user;
    }

    private function persistEntry(Feed $feed, string $title, ?string $authorUrl = null): Entry
    {
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        $entry = new Entry($feed, uniqid('guid-', true), null, $title, $published, $published);
        $entry->setAuthor(new EntryAuthor(null, $authorUrl));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /** @return list<array{int, int, int}> user, entry and term of every muted_entry row */
    private function findMutedRows(): array
    {
        $this->entityManager->clear();

        return array_map(
            static fn (MutedEntry $row): array => [
                $row->getUser()->requireId(),
                $row->getEntry()->requireId(),
                $row->getMutedTerm()->requireId(),
            ],
            $this->entityManager->getRepository(MutedEntry::class)->findAll(),
        );
    }
}
