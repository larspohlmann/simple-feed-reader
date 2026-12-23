<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Enum\SocialNetwork;
use App\Repository\MutedTermCandidateRepository;
use App\Service\Library\Mute\Model\MatchableEntryModel;
use App\Service\Library\Mute\Model\MutedTermSliceModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;

final class MutedTermCandidateRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private MutedTermCandidateRepository $candidates;

    protected function setUp(): void
    {
        parent::setUp();

        $this->candidates = new MutedTermCandidateRepository($this->entityManager);
    }

    public function testTheNewestEntryIdIsZeroWithoutEntries(): void
    {
        self::assertSame(0, $this->candidates->findNewestEntryId());
    }

    public function testTheNewestEntryIdIsTheHighestId(): void
    {
        $feed = $this->persistFeed('https://example.com/a.xml');
        $this->persistEntry($feed, 'older');
        $newest = $this->persistEntry($feed, 'newest');

        self::assertSame($newest->requireId(), $this->candidates->findNewestEntryId());
    }

    public function testMutingSubscribersAreKeyedByFeedAndLeaveOutSubscribersWithoutTerms(): void
    {
        $first = $this->persistFeed('https://example.com/a.xml');
        $second = $this->persistFeed('https://example.com/b.xml');
        $unasked = $this->persistFeed('https://example.com/c.xml');
        $alice = $this->subscribe($this->user('alice@example.com'), $first, $second, $unasked);
        $carol = $this->subscribe($this->user('carol@example.com'), $first);
        $this->subscribe($this->user('bob@example.com'), $first, $second);
        $this->persistMutedTerm($alice, MutedTermKind::Words, 'one');
        $this->persistMutedTerm($alice, MutedTermKind::Words, 'two');
        $this->persistMutedTerm($carol, MutedTermKind::Words, 'one');

        $subscriberIds = $this->candidates->findMutingSubscriberIdsByFeedIds(
            [$first->requireId(), $second->requireId()],
        );

        self::assertEqualsCanonicalizing(
            [$alice->requireId(), $carol->requireId()],
            $subscriberIds[$first->requireId()],
        );
        self::assertEqualsCanonicalizing([$first->requireId(), $second->requireId()], array_keys($subscriberIds));
        self::assertSame([$alice->requireId()], $subscriberIds[$second->requireId()]);
    }

    public function testNoFeedAsksNothing(): void
    {
        self::assertSame([], $this->candidates->findMutingSubscriberIdsByFeedIds([]));
    }

    public function testMatchableEntriesCarryWhatTheMatcherReads(): void
    {
        $feed = $this->persistFeed(NetworkFeedSubscriptions::MASTODON_PROFILE);
        $post = $this->persistEntry($feed, 'A post', 'https://mastodon.social/@Gargron');
        $post->recordText($post->getText()->withSummary('The summary'));
        $this->entityManager->flush();

        $matchable = $this->candidates->findMatchableEntries([$post->requireId()]);

        self::assertEquals(
            [new MatchableEntryModel(
                $post->requireId(),
                $feed->requireId(),
                'A post',
                'The summary',
                SocialNetwork::Mastodon,
                'https://mastodon.social/@Gargron',
            )],
            $matchable,
        );
    }

    public function testNoEntryIdAsksNothing(): void
    {
        self::assertSame([], $this->candidates->findMatchableEntries([]));
    }

    public function testFeedEntriesAfterAreTheFeedsOwnPastTheKeyLowestFirst(): void
    {
        $feed = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $skipped = $this->persistEntry($feed, 'Skipped');
        $this->persistEntry($other, 'Elsewhere');
        $first = $this->persistEntry($feed, 'First');
        $second = $this->persistEntry($feed, 'Second');
        $this->persistEntry($feed, 'Past the limit');

        $entries = $this->candidates->findFeedEntriesAfter($feed->requireId(), $skipped->requireId(), 2);

        self::assertSame(
            [$first->requireId(), $second->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testACategorySlicePrefiltersOnTheLabels(): void
    {
        $feed = $this->persistFeed();
        $user = $this->subscribe($this->user('alice@example.com'), $feed);
        $tagged = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($tagged, 'Sponsored content');
        $this->persistEntry($feed, 'Sponsored');

        $entries = $this->candidates->findCandidates(new MutedTermSliceModel(
            $user->requireId(),
            MutedTermKind::Category,
            'sponsor',
            0,
            $tagged->requireId() + 1,
            null,
        ));

        self::assertSame(
            [$tagged->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testARestrictedSliceReadsOnlyItsFeeds(): void
    {
        [$slice, $inChosen] = $this->persistSliceOfOneChosenFeed();

        $entries = $this->candidates->findFirstCandidates($slice, 10);

        self::assertSame(
            [$inChosen->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testARestrictedIdSpanReadsOnlyItsFeeds(): void
    {
        [$slice, $inChosen] = $this->persistSliceOfOneChosenFeed();

        $entries = $this->candidates->findCandidates($slice);

        self::assertSame(
            [$inChosen->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testFirstCandidatesAreTheLowestIdsAcrossTheFeedsUpToTheLimit(): void
    {
        $first = $this->persistFeed('https://example.com/a.xml');
        $second = $this->persistFeed('https://example.com/b.xml');
        $user = $this->subscribe($this->user('alice@example.com'), $first, $second);
        $oldest = $this->persistEntry($second, 'Hello');
        $next = $this->persistEntry($first, 'Hello');
        $last = $this->persistEntry($second, 'Hello');

        $entries = $this->candidates->findFirstCandidates(new MutedTermSliceModel(
            $user->requireId(),
            MutedTermKind::Words,
            null,
            0,
            $last->requireId(),
            [$first->requireId(), $second->requireId()],
        ), 2);

        self::assertSame(
            [$oldest->requireId(), $next->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testASliceWithNoFeedAsksNothing(): void
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        self::assertSame([], $this->candidates->findFirstCandidates(
            new MutedTermSliceModel(1, MutedTermKind::Words, null, 0, 10, []),
            10,
        ));
        self::assertSame([], $recorder->queries());
    }

    /** @return array{MutedTermSliceModel, Entry} a slice on one of the two followed feeds, and that feed's entry */
    private function persistSliceOfOneChosenFeed(): array
    {
        $chosen = $this->persistFeed('https://example.com/a.xml');
        $other = $this->persistFeed('https://example.com/b.xml');
        $user = $this->subscribe($this->user('alice@example.com'), $chosen, $other);
        $inChosen = $this->persistEntry($chosen, 'Hello');
        $last = $this->persistEntry($other, 'Hello');

        return [
            new MutedTermSliceModel(
                $user->requireId(),
                MutedTermKind::Words,
                null,
                0,
                $last->requireId(),
                [$chosen->requireId()],
            ),
            $inChosen,
        ];
    }

    private function subscribe(User $user, Feed ...$feeds): User
    {
        foreach ($feeds as $feed) {
            $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01')));
        }
        $this->entityManager->flush();

        return $user;
    }
}
