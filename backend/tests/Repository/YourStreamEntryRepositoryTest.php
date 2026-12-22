<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Pagination\EntryCursor;
use App\Repository\CollapseScope;
use App\Repository\DatabasePlatform;
use App\Repository\EntryDuplicateAttacher;
use App\Repository\EntryListPage;
use App\Repository\EntryListRow;
use App\Repository\EntryListSort;
use App\Repository\YourStreamEntryRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\QueryRecorder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class YourStreamEntryRepositoryTest extends DbTestCase
{
    private YourStreamEntryRepository $streamEntries;
    private User $user;
    private Feed $firstFeed;
    private Feed $secondFeed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = new User('stream-collapse@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);
        $this->firstFeed = $this->subscribedFeed('first');
        $this->secondFeed = $this->subscribedFeed('second');
        $streamEntries = self::getContainer()->get(YourStreamEntryRepository::class);
        self::assertInstanceOf(YourStreamEntryRepository::class, $streamEntries);
        $this->streamEntries = $streamEntries;
    }

    /** @param \Closure(YourStreamEntryRepository, int): mixed $read */
    #[DataProvider('provideStreamReads')]
    public function testSqliteStartsEveryReadFromTheMembersAndNotFromEveryEntry(\Closure $read): void
    {
        $connection = $this->entityManager->getConnection();
        if (DatabasePlatform::isMySql($connection)) {
            self::markTestSkipped('EXPLAIN QUERY PLAN is SQLite only.');
        }
        $this->entityManager->flush();
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $read($this->streamEntries, $this->user->requireId());

        $statements = $recorder->queriesMatching('your_stream_entry');
        self::assertCount(1, $statements);
        self::assertStringStartsWith('SELECT /*+ JOIN_PREFIX(', $statements[0]);
        if (preg_match('/your_stream_entry (\w+)/', $statements[0], $member) !== 1) {
            self::fail('no membership alias in ' . $statements[0]);
        }
        $this->forgetPlannerStatistics($connection);
        $firstStep = $connection->fetchAssociative('EXPLAIN QUERY PLAN ' . $statements[0]);
        self::assertIsArray($firstStep);
        self::assertIsString($firstStep['detail']);
        self::assertStringStartsWith('SEARCH ' . $member[1] . ' ', $firstStep['detail']);
    }

    /** Statistics of a few test rows let SQLite start anywhere; without any it plans as on a new install. */
    private function forgetPlannerStatistics(Connection $connection): void
    {
        $connection->executeStatement('ANALYZE sqlite_schema');
        $connection->executeStatement('DELETE FROM sqlite_stat1');
        $connection->executeStatement('ANALYZE sqlite_schema');
    }

    /** @return iterable<string, array{\Closure(YourStreamEntryRepository, int): mixed}> */
    public static function provideStreamReads(): iterable
    {
        yield 'the list' => [
            static fn (YourStreamEntryRepository $streamEntries, int $userId): mixed
                => $streamEntries->listMembers($userId, new EntryListPage()),
        ];
        yield 'the unread list' => [
            static fn (YourStreamEntryRepository $streamEntries, int $userId): mixed
                => $streamEntries->listMembers($userId, new EntryListPage(onlyUnread: true)),
        ];
        yield 'the tally' => [
            static fn (YourStreamEntryRepository $streamEntries, int $userId): mixed
                => $streamEntries->countMembersAndUnread($userId),
        ];
        yield 'mark all read' => [
            static fn (YourStreamEntryRepository $streamEntries, int $userId): mixed
                => $streamEntries->findUnreadMemberIdsUpTo($userId, new \DateTimeImmutable('2026-11-28T00:00:00Z')),
        ];
    }

    public function testACopyOutsideTheStreamNeverHidesTheMemberCopyAndMemberCopiesCollapse(): void
    {
        $nonMemberCopy = $this->entry($this->firstFeed, 'https://example.com/shared-one');
        $memberCopy = $this->entry($this->secondFeed, 'https://example.com/shared-one');
        $earlierMember = $this->entry($this->firstFeed, 'https://example.com/shared-two');
        $laterMember = $this->entry($this->secondFeed, 'https://example.com/shared-two');
        foreach ([$memberCopy, $earlierMember, $laterMember] as $member) {
            $this->entityManager->persist(
                new YourStreamEntry($this->user, $member, new \DateTimeImmutable('2026-11-27 09:00:00'), 1.0, 'stem'),
            );
        }
        $this->entityManager->flush();
        self::assertLessThan($memberCopy->requireId(), $nonMemberCopy->requireId());

        $listed = array_map(
            static fn ($row): int => $row->entry->requireId(),
            $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage()),
        );

        sort($listed);
        self::assertSame([$memberCopy->requireId(), $earlierMember->requireId()], $listed);
        $tally = $this->streamEntries->countMembersAndUnread($this->user->requireId());
        self::assertSame([2, 2], [$tally->unreadCount, $tally->entryCount]);
    }

    public function testAMemberCopyFromASwitchedOutSubscriptionNeverHidesTheVisibleCopy(): void
    {
        $this->member($this->firstFeed, 'https://example.com/shared');
        $visibleCopy = $this->member($this->secondFeed, 'https://example.com/shared');
        $switchedOut = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $this->user, 'feed' => $this->firstFeed]);
        self::assertInstanceOf(Subscription::class, $switchedOut);
        $switchedOut->changeInclusions(new InclusionChange(yourStream: false));
        $this->entityManager->flush();

        $rows = $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage());

        self::assertSame([$visibleCopy->requireId()], EntryListRow::collectEntryIds($rows));
    }

    public function testTheTallyPicksOneSurvivorPerCopyGroupWhateverItsReadStateAndCountsItsUnreadOnly(): void
    {
        $readEarlier = $this->member($this->firstFeed, 'https://example.com/read-first');
        $this->member($this->secondFeed, 'https://example.com/read-first');
        $this->member($this->firstFeed, 'https://example.com/unread-first');
        $readLater = $this->member($this->secondFeed, 'https://example.com/unread-first');
        $readAlone = $this->member($this->firstFeed, 'https://example.com/read-alone');
        $this->member($this->secondFeed, 'https://example.com/unread');
        $markedFeed = $this->subscribedFeed('marked');
        $this->member($markedFeed, 'https://example.com/read-by-the-subscription-mark');
        foreach ([$readEarlier, $readLater, $readAlone] as $read) {
            $state = new EntryState($this->user, $read);
            $state->hide(new \DateTimeImmutable('2026-11-27 09:30:00'));
            $this->entityManager->persist($state);
        }
        $subscription = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $this->user, 'feed' => $markedFeed]);
        self::assertInstanceOf(Subscription::class, $subscription);
        $subscription->setMarkedReadUntil(new \DateTimeImmutable('2026-11-27 08:30:00'));
        $this->entityManager->flush();

        $tally = $this->streamEntries->countMembersAndUnread($this->user->requireId());

        self::assertSame([2, 5], [$tally->unreadCount, $tally->entryCount]);
    }

    public function testAnArticleLeadsWithThePostsThatShareItAsShares(): void
    {
        [$article, $mastodonPost, $blueskyPost] = $this->persistTheYagerCase();
        $this->member($this->secondFeed, 'https://example.com/2026/yager', '2026-11-27T09:30:00Z');
        $this->entityManager->flush();

        $rows = $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage());

        self::assertSame([$article->requireId()], EntryListRow::collectEntryIds($rows));
        self::assertSame(
            [$mastodonPost->requireId(), $blueskyPost->requireId()],
            EntryListRow::collectEntryIds($rows[0]->foldedShares),
        );
    }

    public function testASubscribedPostOutsideTheStreamIsNoShare(): void
    {
        [, $mastodonPost, $blueskyPost] = $this->persistTheYagerCase();
        $this->post($this->mastodonFeed(), '2026-11-27T08:00:00Z', 'https://example.com/2026/yager');

        $rows = $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage());

        self::assertSame(
            [$mastodonPost->requireId(), $blueskyPost->requireId()],
            EntryListRow::collectEntryIds($rows[0]->foldedShares),
        );
    }

    public function testAnOutletArticleOutsideTheStreamHidesNoPost(): void
    {
        $url = 'https://example.com/2026/outside-the-stream';
        $post = $this->memberPost($this->mastodonFeed(), '2026-11-27T08:10:00Z', $url);
        $this->entry($this->firstFeed, $url, '2026-11-27T09:00:00Z');

        $rows = $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage());

        self::assertSame([$post->requireId()], EntryListRow::collectEntryIds($rows));
    }

    public function testWithoutTheArticleEveryPostIsItsOwnRowWithoutShares(): void
    {
        $url = 'https://example.com/2026/unsubscribed-outlet';
        $later = $this->memberPost($this->mastodonFeed(), '2026-11-27T08:10:00Z', $url);
        $earliest = $this->memberPost($this->blueskyFeed(), '2026-11-27T08:05:00Z', $url);

        $rows = $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage());

        self::assertSame([$later->requireId(), $earliest->requireId()], EntryListRow::collectEntryIds($rows));
        self::assertSame([[], []], [$rows[0]->foldedShares, $rows[1]->foldedShares]);
    }

    public function testAScopeThatDoesNotFoldArticlesLeavesTheSurvivorsUntouched(): void
    {
        $this->persistTheYagerCase();
        $this->member($this->secondFeed, 'https://example.com/2026/unrelated', '2026-11-27T07:00:00Z');
        $this->entityManager->flush();
        $rows = $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage());
        self::assertGreaterThan(1, \count($rows));
        $attacher = self::getContainer()->get(EntryDuplicateAttacher::class);
        self::assertInstanceOf(EntryDuplicateAttacher::class, $attacher);

        $attached = $attacher->attachFoldedShares(
            $rows,
            CollapseScope::fromScope(static function (): void {
            }),
            $this->user->requireId(),
        );

        self::assertSame($rows, $attached);
    }

    public function testSharesPublishedTogetherComeHigherIdFirst(): void
    {
        $url = 'https://example.com/2026/together';
        $lower = $this->memberPost($this->mastodonFeed(), '2026-11-27T08:00:00Z', $url);
        $higher = $this->memberPost($this->blueskyFeed(), '2026-11-27T08:00:00Z', $url);
        $this->member($this->firstFeed, $url, '2026-11-27T09:00:00Z');
        $this->entityManager->flush();

        $rows = $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage());

        self::assertSame(
            [$higher->requireId(), $lower->requireId()],
            EntryListRow::collectEntryIds($rows[0]->foldedShares),
        );
    }

    public function testTheSharesLookupForcesTheArticleHashIndex(): void
    {
        $this->persistTheYagerCase();
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->streamEntries->listMembers($this->user->requireId(), new EntryListPage());

        self::assertCount(1, $recorder->queriesMatching(' idx_entry_article_hash)'));
    }

    public function testAPageStaysFullAndNoFoldedPostTurnsUpLater(): void
    {
        $articles = [];
        foreach (['10', '11', '12'] as $hour) {
            $url = 'https://example.com/story-' . $hour;
            $this->memberPost($this->mastodonFeed(), \sprintf('2026-11-27T%s:30:00Z', $hour), $url);
            $articles[] = $this->member($this->firstFeed, $url, \sprintf('2026-11-27T%s:00:00Z', $hour));
        }
        $this->entityManager->flush();
        $userId = $this->user->requireId();

        $firstPage = $this->streamEntries->listMembers($userId, new EntryListPage(limit: 2));
        self::assertSame(
            [$articles[2]->requireId(), $articles[1]->requireId()],
            EntryListRow::collectEntryIds($firstPage),
        );
        $last = $firstPage[1];
        $cursor = new EntryCursor(EntryListSort::PublishedDate->requireInstant($last), $last->entry->requireId());
        $secondPage = $this->streamEntries->listMembers($userId, new EntryListPage($cursor, 2));

        self::assertSame([$articles[0]->requireId()], EntryListRow::collectEntryIds($secondPage));
    }

    public function testTheTallyCountsAFoldedGroupOnce(): void
    {
        $this->persistTheYagerCase();

        $tally = $this->streamEntries->countMembersAndUnread($this->user->requireId());

        self::assertSame([1, 1], [$tally->unreadCount, $tally->entryCount]);
    }

    public function testMarkAllReadReachesTheFoldedPosts(): void
    {
        $group = $this->persistTheYagerCase();

        $ids = $this->streamEntries->findUnreadMemberIdsUpTo(
            $this->user->requireId(),
            new \DateTimeImmutable('2026-11-28T00:00:00Z'),
        );

        sort($ids);
        $expected = array_map(static fn (Entry $entry): int => $entry->requireId(), $group);
        sort($expected);
        self::assertSame($expected, $ids);
    }

    public function testAReadArticleStillHidesItsUnreadPosts(): void
    {
        [$article] = $this->persistTheYagerCase();
        $state = new EntryState($this->user, $article);
        $state->hide(new \DateTimeImmutable('2026-11-27 12:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $rows = $this->streamEntries->listMembers(
            $this->user->requireId(),
            new EntryListPage(onlyUnread: true),
        );

        self::assertSame([], $rows);
    }

    /**
     * @return array{Entry, Entry, Entry} the article, then the Mastodon post, then the Bluesky post
     */
    private function persistTheYagerCase(): array
    {
        $url = 'https://example.com/2026/yager';
        $mastodonPost = $this->memberPost($this->mastodonFeed(), '2026-11-27T08:10:00Z', $url);
        $blueskyPost = $this->memberPost($this->blueskyFeed(), '2026-11-27T08:05:00Z', $url);
        $article = $this->member($this->firstFeed, $url, '2026-11-27T09:00:00Z');
        $this->entityManager->flush();

        return [$article, $mastodonPost, $blueskyPost];
    }

    private function memberPost(Feed $feed, string $publishedAt, string $articleUrl): Entry
    {
        $post = $this->post($feed, $publishedAt, $articleUrl);
        $this->entityManager->persist(
            new YourStreamEntry($this->user, $post, new \DateTimeImmutable('2026-11-27 09:00:00'), 1.0, 'stem'),
        );
        $this->entityManager->flush();

        return $post;
    }

    private function post(Feed $feed, string $publishedAt, string $articleUrl): Entry
    {
        $published = new \DateTimeImmutable($publishedAt);
        $post = new Entry($feed, 'post-' . uniqid('', true), null, 'Post', $published, $published);
        $post->setPublishedAt($published);
        $post->getLocation()->setArticleHash(hash('sha256', $articleUrl));
        $this->entityManager->persist($post);
        $this->entityManager->flush();

        return $post;
    }

    private function mastodonFeed(): Feed
    {
        return $this->socialFeed(NetworkFeedSubscriptions::MASTODON_PROFILE);
    }

    private function blueskyFeed(): Feed
    {
        return $this->socialFeed(NetworkFeedSubscriptions::BLUESKY_PROFILE);
    }

    private function socialFeed(string $url): Feed
    {
        $feed = $this->entityManager->getRepository(Feed::class)->findOneBy(['url' => $url]);

        return $feed ?? (new NetworkFeedSubscriptions($this->entityManager))->subscribe($this->user, $url)->getFeed();
    }

    private function member(Feed $feed, string $url, string $publishedAt = '2026-11-27T08:00:00Z'): Entry
    {
        $entry = $this->entry($feed, $url, $publishedAt);
        $this->entityManager->persist(
            new YourStreamEntry($this->user, $entry, new \DateTimeImmutable('2026-11-27 09:00:00'), 1.0, 'stem'),
        );

        return $entry;
    }

    private function subscribedFeed(string $name): Feed
    {
        $feed = new Feed('https://example.com/collapse-' . $name . '.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(
            new Subscription($this->user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );

        return $feed;
    }

    private function entry(Feed $feed, string $url, string $publishedAt = '2026-11-27T08:00:00Z'): Entry
    {
        $date = new \DateTimeImmutable($publishedAt);
        $entry = new Entry($feed, 'guid-' . uniqid('', true), $url, 'Copy', $date, $date, hash('sha256', $url));
        $entry->setPublishedAt($date);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }
}
