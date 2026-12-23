<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\MutedEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\MutedTermCandidateRepository;
use App\Service\Library\Mute\Model\MatchableEntryModel;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\QueryRecorder;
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

    public function testArrivalPassesOverAFeedNobodyMutesAndMatchesTheNextEntry(): void
    {
        $quiet = $this->persistFeed('https://example.com/quiet.xml');
        $feed = $this->persistFeed();
        $this->subscribedUser('bob@example.com', $quiet);
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $passedOver = $this->persistEntry($quiet, '(g+) unmuted');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        self::assertSame([$entry->requireId()], $this->matcher->matchArrived([$passedOver, $entry]));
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

    public function testArrivalMutesAnEntryWhoseWholeTitleIsATitleTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $term = $this->persistMutedTerm($alice, MutedTermKind::Title, 'Weekly Roundup');
        $entry = $this->persistEntry($feed, '  WEEKLY   roundup ');
        $this->persistEntry($feed, 'The Weekly Roundup is back');

        $this->matcher->matchArrived([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $term->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testArrivalLeavesAnEntryWhoseTitleOnlyContainsATitleTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Title, 'Weekly Roundup');
        $entry = $this->persistEntry($feed, 'The Weekly Roundup is back');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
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

    public function testMatchTermsLeavesOtherSubscribersAlone(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $bob = $this->subscribedUser('bob@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $bobsTerm = $this->persistMutedTerm($bob, MutedTermKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        self::assertSame(1, $this->matcher->matchTerms(
            [MutedTermModel::fromTerm($bobsTerm, null)],
            [MatchableEntryModel::fromEntry($entry)],
        ));

        self::assertSame([[$bob->requireId(), $entry->requireId(), $bobsTerm->requireId()]], $this->findMutedRows());
    }

    public function testMatchTermsWritesOnlyTheEntriesTheTermsMatch(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $term = $this->persistMutedTerm($alice, MutedTermKind::Words, 'tablet');
        $matching = $this->persistEntry($feed, 'A tablet');
        $other = $this->persistEntry($feed, 'A phone');

        self::assertSame(1, $this->matcher->matchTerms(
            [MutedTermModel::fromTerm($term, null)],
            [MatchableEntryModel::fromEntry($matching), MatchableEntryModel::fromEntry($other)],
        ));

        self::assertSame([[$alice->requireId(), $matching->requireId(), $term->requireId()]], $this->findMutedRows());
    }

    public function testArrivalMutesAnEntryWhoseCategoryIsACategoryTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $term = $this->persistMutedTerm($alice, MutedTermKind::Category, 'sponsored');
        $entry = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($entry, 'News', 'Sponsored');

        self::assertSame([$entry->requireId()], $this->matcher->matchArrived([$entry]));
        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $term->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testArrivalLeavesAnEntryWhoseCategoryOnlyContainsTheTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Category, 'sport');
        $entry = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($entry, 'Motorsport');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
    }

    public function testArrivalLeavesAnEntryWithoutCategories(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Category, 'sponsored');
        $entry = $this->persistEntry($feed, 'Hello');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
    }

    public function testArrivalGivesEachEntryOfAMixedBatchItsOwnCategories(): void
    {
        $feed = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $bob = $this->subscribedUser('bob@example.com', $other);
        $aliceTerm = $this->persistMutedTerm($alice, MutedTermKind::Category, 'sponsored');
        $this->persistMutedTerm($bob, MutedTermKind::Category, 'sport');
        $tagged = $this->persistEntry($feed, 'Tagged');
        $plain = $this->persistEntry($feed, 'Plain');
        $bobs = $this->persistEntry($other, 'Bobs');
        $this->persistCategories($tagged, 'Sponsored');
        $this->persistCategories($plain, 'News');
        $this->persistCategories($bobs, 'Sponsored');

        self::assertSame([$tagged->requireId()], $this->matcher->matchArrived([$plain, $tagged, $bobs]));
        self::assertSame(
            [[$alice->requireId(), $tagged->requireId(), $aliceTerm->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testMatchTermsMutesByCategory(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $term = $this->persistMutedTerm($alice, MutedTermKind::Category, 'sponsored');
        $entry = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($entry, 'Sponsored');
        $candidates = new MutedTermCandidateRepository($this->entityManager);

        self::assertSame(1, $this->matcher->matchTerms(
            [MutedTermModel::fromTerm($term, null)],
            $candidates->findMatchableEntries([$entry->requireId()]),
        ));
    }

    public function testRematchKeepsAnEntryMutedByItsCategory(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $term = $this->persistMutedTerm($alice, MutedTermKind::Category, 'sponsored');
        $entry = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($entry, 'Sponsored');
        $this->matcher->matchArrived([$entry]);

        $this->matcher->rematch([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $term->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testArrivalMutesOnlyInTheChosenFeed(): void
    {
        $chosen = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $other);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, '(g+)', $chosen);
        $elsewhere = $this->persistEntry($other, '(g+) Neues');
        $muted = $this->persistEntry($chosen, '(g+) Neues');

        self::assertSame([$muted->requireId()], $this->matcher->matchArrived([$elsewhere, $muted]));
    }

    public function testArrivalNamesTheLowestIdTermThatAppliesToTheFeed(): void
    {
        $feed = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->subscribe($alice, $other);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, 'tablet', $other);
        $onAllFeeds = $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) tablet');

        $this->matcher->matchArrived([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $onAllFeeds->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testATermWithNoFeedLeftMutesNothing(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
    }

    public function testArrivalReadsTheChosenFeedsOnceForAllTerms(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, '(g+)', $feed);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, 'tablet', $feed);
        $entries = [$this->persistEntry($feed, '(g+) Neues'), $this->persistEntry($feed, 'A tablet')];
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->matcher->matchArrived($entries);

        self::assertCount(1, $recorder->queriesMatching('muted_term_subscription'));
    }

    public function testRematchKeepsARestrictedTermOutOfOtherFeeds(): void
    {
        $chosen = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $other);
        $term = $this->persistRestrictedTerm($alice, MutedTermKind::Words, '(g+)', $chosen);
        $muted = $this->persistEntry($chosen, '(g+) Neues');
        $elsewhere = $this->persistEntry($other, '(g+) Neues');

        $this->matcher->rematch([$muted, $elsewhere]);

        self::assertSame(
            [[$alice->requireId(), $muted->requireId(), $term->requireId()]],
            $this->findMutedRows(),
        );
    }

    private function subscribedUser(string $email, Feed $feed): User
    {
        $user = $this->user($email);
        $this->subscribe($user, $feed);

        return $user;
    }

    private function subscribe(User $user, Feed $feed): void
    {
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 00:00:00')));
        $this->entityManager->flush();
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
