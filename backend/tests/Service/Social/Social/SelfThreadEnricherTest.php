<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Social;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\LinkCardContent;
use App\Entity\ShareEnrichment;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\ShareEnrichmentKind;
use App\Enum\ShareKind;
use App\Enum\SocialNetwork;
use App\Repository\SubscriptionEntryCountRepository;
use App\Service\Content\Comments\Exception\CommentsUnavailableException;
use App\Service\Content\Comments\Model\CommentAuthorModel;
use App\Service\Content\Comments\Model\CommentEmbedsModel;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Ingestion\Ingest\Pass\FeedIngestContext;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;
use App\Service\Social\BlueskyPost\Support\AtPostUri;
use App\Service\Social\Social\Exception\SocialNetworkThrottledException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Pass\ReplyNode;
use App\Service\Social\Social\SelfThreadEnricher;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\EntryIngestors;
use App\Tests\Support\EntryUrlHashes;
use App\Tests\Support\FakeReplyThreadSource;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\SelfThreadEnrichers;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\ThreadChains;
use Symfony\Component\Clock\MockClock;

final class SelfThreadEnricherTest extends DbTestCase
{
    use ReloadsEntities;

    private const string POST = 'at://did:plc:test/app.bsky.feed.post/root';
    private const string FIRST_REPLY = 'at://did:plc:test/app.bsky.feed.post/c1';
    private const string SECOND_REPLY = 'at://did:plc:test/app.bsky.feed.post/c2';
    private const string LINKED_PAGE = 'https://example.com/story';
    private const string LINKED_TEXT = '<p>Read this. ' . self::LINKED_PAGE . '</p>';

    private MockClock $clock;
    private FakeReplyThreadSource $thread;
    private RecordingLogger $logger;
    private RecordingSearchIndexWriter $index;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-10-17 12:00:00', 'UTC');
        $this->thread = new FakeReplyThreadSource();
        $this->logger = new RecordingLogger();
        $this->index = new RecordingSearchIndexWriter();
        $this->feed = new Feed('https://bsky.app/profile/test/rss');
        $this->feed->classifyAs(SocialNetwork::Bluesky);
        $this->entityManager->persist($this->feed);
    }

    public function testFoldsTheChainAndDequeues(): void
    {
        $entry = $this->queuedEntry();
        $this->thread->readsReplies([
            self::ownReply('<p>one</p>', '2026-10-17 10:00:00', [
                self::ownReply('<p>two</p>', '2026-10-17 10:01:00', [], new LinkCardContent(
                    'https://a.example/',
                    'A',
                    null,
                    null,
                    'a.example',
                )),
            ]),
        ]);

        $this->enricher()->enrich($this->feed);

        $posts = ThreadChains::repository($this->entityManager)->findChainsByRootIds([$entry->requireId()]);
        self::assertCount(2, $posts[$entry->requireId()]);
        self::assertSame(2, $entry->selectDiscussionCounts()->getSelfReplyCount());
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
        self::assertContains('inPublic ' . self::POST, $this->thread->calls);
    }

    public function testAPostAnsweringOneNotStoredStaysARootAndFoldsItsThread(): void
    {
        $entry = $this->queuedEntry();
        $this->thread->readsParent('https://mastodon.example/@bob/100');
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);

        $this->enricher()->enrich($this->feed);

        self::assertNull($entry->getParent());
        self::assertSame([$entry->requireId()], $this->foldedEntryIds());
    }

    public function testAStoredReplyIsLinkedInsteadOfCopied(): void
    {
        $user = new User('self-thread-list@example.com', $this->clock->now());
        $this->entityManager->persist($user);
        $subscription = new Subscription($user, $this->feed, $this->clock->now());
        $this->entityManager->persist($subscription);
        $root = $this->queuedPost(self::POST);
        $first = $this->storedPost(self::FIRST_REPLY);
        $this->thread->readsReplies([
            self::ownReplyAt(self::FIRST_REPLY, '<p>one</p>', [self::ownReplyAt(self::SECOND_REPLY, '<p>two</p>')]),
        ]);

        $this->enricher()->enrich($this->feed);

        self::assertSame($root, $first->getParent());
        self::assertSame($first, $this->storedAt(self::SECOND_REPLY)->getParent());
        self::assertSame([[$first->requireId()]], $this->index->forgets);
        self::assertSame(3, $this->entityManager->getRepository(Entry::class)->count(['feed' => $this->feed]));
        $entryCounts = self::getContainer()->get(SubscriptionEntryCountRepository::class);
        self::assertInstanceOf(SubscriptionEntryCountRepository::class, $entryCounts);
        self::assertSame(1, $entryCounts->forUser($user->requireId())[$subscription->requireId()]->count);
    }

    public function testAReplyProcessedFirstLinksToItsStoredParentAndFoldsNothing(): void
    {
        $root = $this->storedPost(self::POST);
        $first = $this->queuedPost(self::FIRST_REPLY);
        $this->thread->readsParent(self::webUrl(self::POST));
        $this->thread->readsReplies([self::ownReplyAt(self::SECOND_REPLY, '<p>two</p>')]);

        $this->enricher()->enrich($this->feed);

        self::assertSame($root, $first->getParent());
        self::assertSame([[$first->requireId()]], $this->index->forgets);
        self::assertSame(2, $this->entityManager->getRepository(Entry::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
    }

    public function testARootFoldedAfterItsReplyWasLinkedStillGetsTheRestOfItsThread(): void
    {
        $root = $this->queuedPost(self::POST, '-1 minute');
        $first = $this->queuedPost(self::FIRST_REPLY, '-2 minutes');
        $this->thread->readsParent(self::webUrl(self::POST));
        $this->thread->readsRepliesOf(self::FIRST_REPLY, []);
        $this->thread->readsRepliesOf(self::POST, [
            self::ownReplyAt(self::FIRST_REPLY, '<p>one</p>', [self::ownReplyAt(self::SECOND_REPLY, '<p>two</p>')]),
        ]);

        $this->enricher()->enrich($this->feed);

        self::assertSame($root, $first->getParent());
        self::assertSame($first, $this->storedAt(self::SECOND_REPLY)->getParent());
    }

    public function testAContinuationsRowIsDroppedUnread(): void
    {
        $root = $this->storedPost(self::POST);
        $first = $this->queuedPost(self::FIRST_REPLY);
        $first->setParent($root);
        $this->entityManager->flush();

        $this->enricher()->enrich($this->feed);

        self::assertSame([], $this->thread->calls);
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
    }

    public function testALaterRssArrivalOfACreatedContinuationIsSkipped(): void
    {
        $this->queuedPost(self::POST);
        $this->thread->readsReplies([self::ownReplyAt(self::FIRST_REPLY, '<p>one</p>')]);
        $this->enricher()->enrich($this->feed);
        $created = $this->storedAt(self::FIRST_REPLY);

        $arrived = EntryIngestors::build($this->entityManager, $this->clock)->ingest(
            $this->feed,
            new ParsedFeedModel(null, null, null, null, [new ParsedEntryModel(
                guid: self::FIRST_REPLY,
                url: 'https://bsky.app/profile/test.example/post/c1',
                headline: Headline::fromFeed(''),
                author: null,
                summary: null,
                contentHtml: '<p>one</p>',
                publishedAt: null,
            )]),
            new FeedIngestContext($this->clock->now(), null),
        );

        self::assertSame([], $arrived);
        self::assertNotSame(self::FIRST_REPLY, $created->getGuid());
    }

    public function testARootThatSharesALinkMovesOnToLinkCards(): void
    {
        $entry = $this->queuedEntry();
        $entry->setShareKind(ShareKind::Link);
        $entry->recordText($entry->getText()->withContentHtml(self::LINKED_TEXT));
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);

        $this->enricher()->enrich($this->feed);

        $row = $this->onlyRow();
        self::assertSame(ShareEnrichmentKind::LinkCards, $row->getKind());
        self::assertNull($this->claimedAtOf($row));
    }

    public function testAQuotedPostWhoseTextLinksAPageMovesOnToLinkCards(): void
    {
        $entry = $this->queuedEntry();
        $entry->setShareKind(ShareKind::Quote);
        $entry->recordText($entry->getText()->withContentHtml(self::LINKED_TEXT));
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);

        $this->enricher()->enrich($this->feed);

        self::assertSame(ShareEnrichmentKind::LinkCards, $this->onlyRow()->getKind());
        $posts = ThreadChains::repository($this->entityManager)->findChainsByRootIds([$entry->requireId()]);
        self::assertCount(1, $posts[$entry->requireId()]);
    }

    public function testARootThatSharesNothingIsDroppedThoughItsTextLinksAPage(): void
    {
        $entry = $this->queuedEntry();
        $entry->recordText($entry->getText()->withContentHtml(self::LINKED_TEXT));
        $this->entityManager->flush();
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);

        $this->enricher()->enrich($this->feed);

        self::assertSame([$entry->requireId()], $this->foldedEntryIds());
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
    }

    public function testGivenUpRowsTakeNoThreadSlot(): void
    {
        for ($index = 0; $index < 30; $index++) {
            $this->queuedEntry(sprintf('-4 days -%d minutes', $index), self::POST . '-old-' . $index);
        }
        $live = $this->queuedEntry('-1 minute', self::POST . '-live');
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);

        $this->enricher()->enrich($this->feed);

        self::assertSame(['inPublic ' . self::POST . '-live'], $this->publicAsks());
        self::assertSame([$live->requireId()], $this->foldedEntryIds());
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
    }

    public function testEachFoldIsStoredBeforeTheNextThreadIsAsked(): void
    {
        $this->queuedEntry('-2 minutes', self::POST . '-1');
        $this->queuedEntry('-1 minute', self::POST . '-2');
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);
        $storedFolds = [];
        $this->thread->duringEachPublicAsk(function () use (&$storedFolds): void {
            $storedFolds[] = \count($this->foldedEntryIds());
        });

        $this->enricher()->enrich($this->feed);

        self::assertSame([0, 1], $storedFolds);
    }

    public function testALinkRootWhoseLinkIsAlreadyCardedIsDequeued(): void
    {
        $entry = $this->queuedEntry();
        $entry->setShareKind(ShareKind::Link);
        $entry->recordText($entry->getText()->withContentHtml(self::LINKED_TEXT));
        PostEnrichers::linkCards($this->entityManager)->append($entry, [
            SharedLinks::of(
                $this->entityManager,
                new LinkCardContent(self::LINKED_PAGE, 'Story', null, null, 'example.com'),
            ),
        ]);
        $this->entityManager->flush();
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);

        $this->enricher()->enrich($this->feed);

        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
    }

    public function testARowPastTheGiveUpWindowWhoseRootLinksAPageMovesOnToLinkCardsUnasked(): void
    {
        $entry = $this->queuedEntry('-4 days');
        $entry->setShareKind(ShareKind::Link);
        $entry->recordText($entry->getText()->withContentHtml(self::LINKED_TEXT));
        $this->entityManager->flush();

        $this->enricher()->enrich($this->feed);

        self::assertSame([], $this->thread->calls);
        $row = $this->onlyRow();
        self::assertSame(ShareEnrichmentKind::LinkCards, $row->getKind());
        self::assertNull($this->claimedAtOf($row));
    }

    public function testAnEntryWithoutASocialAddressIsDropped(): void
    {
        $this->queuedEntry(guid: 'https://example.com/not-a-post');

        $this->enricher()->enrich($this->feed);

        self::assertSame([], $this->thread->calls);
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
    }

    public function testAnEntryWithoutASocialAddressWhoseRootLinksAPageMovesOnToLinkCards(): void
    {
        $entry = $this->queuedEntry(guid: 'https://example.com/not-a-post');
        $entry->setShareKind(ShareKind::Link);
        $entry->recordText($entry->getText()->withContentHtml(self::LINKED_TEXT));
        $this->entityManager->flush();

        $this->enricher()->enrich($this->feed);

        self::assertSame([], $this->thread->calls);
        self::assertSame(ShareEnrichmentKind::LinkCards, $this->onlyRow()->getKind());
    }

    public function testAThrottledNetworkLeavesTheRowQueued(): void
    {
        $this->queuedEntry();
        $this->thread->throttlePublicThreadFor(30);

        $this->enricher()->enrich($this->feed);

        self::assertSame([], $this->thread->calls);
        $row = $this->onlyRow();
        self::assertSame(ShareEnrichmentKind::SelfThread, $row->getKind());
        self::assertNull($this->claimedAtOf($row));
    }

    public function testAnUnreachableThreadFoldsNothingAndDequeues(): void
    {
        $entry = $this->queuedEntry();
        $this->thread->failInPublicWith(new SocialNetworkUnreachableException('down'));

        $this->enricher()->enrich($this->feed);

        $posts = ThreadChains::repository($this->entityManager)->findChainsByRootIds([$entry->requireId()]);
        self::assertSame([], $posts);
        self::assertSame(0, $entry->selectDiscussionCounts()->getSelfReplyCount());
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
        self::assertSame(['warning'], array_column($this->logger->records, 'level'));
    }

    public function testAThreadGoneFromTheNetworkFoldsNothingAndDequeues(): void
    {
        $entry = $this->queuedEntry();
        $this->thread->failInPublicWith(new SocialPostNotFoundException('gone'));

        $this->enricher()->enrich($this->feed);

        $this->assertDequeuedUnfoldedWithAWarning($entry);
    }

    public function testAnUnreadableThreadFoldsNothingAndDequeues(): void
    {
        $entry = $this->queuedEntry();
        $this->thread->failRepliesWith(new CommentsUnavailableException('no descendants'));

        $this->enricher()->enrich($this->feed);

        $this->assertDequeuedUnfoldedWithAWarning($entry);
    }

    public function testAThrottleDuringTheCallLeavesTheRowQueued(): void
    {
        $entry = $this->queuedEntry();
        $this->thread->failInPublicWith(new SocialNetworkThrottledException('slow down', 30));

        $this->enricher()->enrich($this->feed);

        $row = $this->onlyRow();
        self::assertSame(ShareEnrichmentKind::SelfThread, $row->getKind());
        self::assertNull($this->claimedAtOf($row));
        $posts = ThreadChains::repository($this->entityManager)->findChainsByRootIds([$entry->requireId()]);
        self::assertSame([], $posts);
        self::assertSame([], $this->logger->records);
    }

    public function testARowQueuedExactlyAtTheGiveUpCutoffIsStillAsked(): void
    {
        $entry = $this->queuedEntry('-3 days');
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);

        $this->enricher()->enrich($this->feed);

        self::assertSame([$entry->requireId()], $this->foldedEntryIds());
    }

    public function testAFeedWithNothingQueuedCostsOneQuery(): void
    {
        $this->entityManager->flush();
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->enricher()->enrich($this->feed);

        self::assertCount(1, $recorder->queries());
        self::assertSame([], $this->logger->records);
    }

    public function testRowsPastTheGiveUpWindowAreDropped(): void
    {
        $this->queuedEntry('-4 days');

        $this->enricher()->enrich($this->feed);

        self::assertSame([], $this->thread->calls);
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
    }

    public function testFoldingAnEntryAgainStoresNoSecondContinuation(): void
    {
        $entry = $this->queuedEntry();
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);
        $this->enricher()->enrich($this->feed);
        $this->entityManager->persist(
            new ShareEnrichment($entry, ShareEnrichmentKind::SelfThread, $this->clock->now()),
        );
        $this->entityManager->flush();

        $this->enricher()->enrich($this->feed);

        $posts = ThreadChains::repository($this->entityManager)->findChainsByRootIds([$entry->requireId()]);
        self::assertCount(1, $posts[$entry->requireId()]);
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
        self::assertSame([], $this->logger->records);
    }

    public function testAPassStartsNoThreadThatCouldOutlastTheLeaseAndReleasesTheRest(): void
    {
        $first = $this->queuedEntry('-3 minutes', self::POST . '-1');
        $this->queuedEntry('-2 minutes', self::POST . '-2');
        $this->queuedEntry('-1 minute', self::POST . '-3');
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);
        $this->thread->duringEachPublicAsk(fn () => $this->clock->sleep(31));

        $this->enricher()->enrich($this->feed);

        self::assertSame(['inPublic ' . self::POST . '-1'], $this->publicAsks());
        self::assertSame([$first->requireId()], $this->foldedEntryIds());
        self::assertSame([null, null], $this->claimsOfRemainingRows());
    }

    public function testAPassKeepsStartingThreadsWhileTheyFitTheLease(): void
    {
        $this->queuedEntry('-2 minutes', self::POST . '-1');
        $this->queuedEntry('-1 minute', self::POST . '-2');
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);
        $this->thread->duringEachPublicAsk(fn () => $this->clock->sleep(30));

        $this->enricher()->enrich($this->feed);

        self::assertCount(2, $this->publicAsks());
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
    }

    public function testCompletingFoldsAtMostTwoThreads(): void
    {
        $first = $this->queuedEntry('-3 minutes', self::POST . '-1');
        $second = $this->queuedEntry('-2 minutes', self::POST . '-2');
        $this->queuedEntry('-1 minute', self::POST . '-3');
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);
        $this->thread->readsRepliesOf(self::POST . '-2', [self::ownReply('<p>two</p>', '2026-10-17 10:00:00')]);

        $queued = PostEnrichers::enrichments($this->entityManager)->findBy([], ['queuedAt' => 'ASC']);

        $this->enricher()->complete($queued);

        self::assertCount(2, $this->publicAsks());
        self::assertEqualsCanonicalizing([$first->requireId(), $second->requireId()], $this->foldedEntryIds());
        self::assertSame([null], $this->claimsOfRemainingRows());
    }

    public function testEveryRowAThrottleLeftUnreadIsReleased(): void
    {
        $this->queuedEntry('-2 minutes', self::POST . '-1');
        $this->queuedEntry('-1 minute', self::POST . '-2');
        $this->thread->failInPublicWith(new SocialNetworkThrottledException('slow down', 30));

        $this->enricher()->enrich($this->feed);

        self::assertCount(2, $this->publicAsks());
        self::assertSame([null, null], $this->claimsOfRemainingRows());
    }

    public function testARowWhoseLeaseAnotherWorkerTookOverIsNotFolded(): void
    {
        $this->queuedEntry();
        $this->thread->readsReplies([self::ownReply('<p>one</p>', '2026-10-17 10:00:00')]);
        $this->thread->duringEachPublicAsk(function (): void {
            $this->entityManager->getConnection()->executeStatement(
                "UPDATE share_enrichment SET claimed_at = '2026-10-17 12:01:30'",
            );
        });

        $this->enricher()->enrich($this->feed);

        self::assertSame([], $this->foldedEntryIds());
        $row = $this->onlyRow();
        self::assertSame(ShareEnrichmentKind::SelfThread, $row->getKind());
        self::assertSame('2026-10-17 12:01:30', $this->claimedAtOf($row));
    }

    private function enricher(): SelfThreadEnricher
    {
        return SelfThreadEnrichers::build(
            $this->entityManager,
            $this->clock,
            $this->thread,
            $this->logger,
            $this->index,
        );
    }

    private function queuedEntry(string $queuedAt = 'now', string $guid = self::POST): Entry
    {
        $now = new \DateTimeImmutable('2026-10-17 12:00:00');
        $entry = new Entry($this->feed, $guid, null, 'Post', $now, $now);
        $this->entityManager->persist($entry);
        $this->entityManager->persist(new ShareEnrichment(
            $entry,
            ShareEnrichmentKind::SelfThread,
            $now->modify($queuedAt),
        ));
        $this->entityManager->flush();

        return $entry;
    }

    private function storedPost(string $guid): Entry
    {
        $now = $this->clock->now();
        $url = self::webUrl($guid);
        $entry = new Entry(
            $this->feed,
            $guid,
            $url,
            'Post',
            $now,
            $now,
            EntryUrlHashes::production()->hashEntryUrl($guid, $url),
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function queuedPost(string $guid, string $queuedAt = 'now'): Entry
    {
        $entry = $this->storedPost($guid);
        $this->entityManager->persist(new ShareEnrichment(
            $entry,
            ShareEnrichmentKind::SelfThread,
            $this->clock->now()->modify($queuedAt),
        ));
        $this->entityManager->flush();

        return $entry;
    }

    private function storedAt(string $guid): Entry
    {
        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['location.url' => self::webUrl($guid)]);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    private static function webUrl(string $guid): string
    {
        $url = AtPostUri::webUrl($guid);
        self::assertNotNull($url);

        return $url;
    }

    private function assertDequeuedUnfoldedWithAWarning(Entry $entry): void
    {
        $posts = ThreadChains::repository($this->entityManager)->findChainsByRootIds([$entry->requireId()]);
        self::assertSame([], $posts);
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count([]));
        self::assertSame(['warning'], array_column($this->logger->records, 'level'));
        $context = $this->logger->records[0]['context'];
        self::assertSame(self::POST, $context['address'] ?? null);
        self::assertInstanceOf(\RuntimeException::class, $context['exception'] ?? null);
    }

    /** @return list<string> */
    private function publicAsks(): array
    {
        return array_values(array_filter(
            $this->thread->calls,
            static fn (string $call): bool => str_starts_with($call, 'inPublic '),
        ));
    }

    /** @return list<int> */
    private function foldedEntryIds(): array
    {
        return array_map(
            static fn (mixed $entryId): int => \is_numeric($entryId) ? (int) $entryId : 0,
            $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT DISTINCT continuation.parent_id FROM entry continuation'
                . ' JOIN entry root ON root.id = continuation.parent_id WHERE root.parent_id IS NULL'
                . ' ORDER BY continuation.parent_id',
            ),
        );
    }

    /** @return list<mixed> the claim of each row still queued, oldest first */
    private function claimsOfRemainingRows(): array
    {
        return array_map(
            static fn (mixed $claimedAt): mixed => $claimedAt ?: null,
            $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT claimed_at FROM share_enrichment WHERE kind = ? ORDER BY queued_at',
                [ShareEnrichmentKind::SelfThread->value],
            ),
        );
    }

    private function onlyRow(): ShareEnrichment
    {
        $rows = $this->entityManager->getRepository(ShareEnrichment::class)->findAll();
        self::assertCount(1, $rows);

        return $this->reload($rows[0]);
    }

    private function claimedAtOf(ShareEnrichment $row): mixed
    {
        return $this->entityManager->getConnection()->fetchOne(
            'SELECT claimed_at FROM share_enrichment WHERE id = ?',
            [$row->requireId()],
        ) ?: null;
    }

    /** @param list<ReplyNode> $replies */
    private static function ownReplyAt(string $guid, string $html, array $replies = []): ReplyNode
    {
        return new ReplyNode(
            new \DateTimeImmutable('2026-10-17 10:00:00'),
            static fn (?\DateTimeImmutable $at): EntryCommentModel => new EntryCommentModel(
                new CommentAuthorModel('A', null, null, null),
                self::webUrl($guid),
                $at,
                $html,
                true,
            ),
            $replies,
            null,
            true,
            null,
        );
    }

    /** @param list<ReplyNode> $replies */
    private static function ownReply(
        string $html,
        string $publishedAt,
        array $replies = [],
        ?LinkCardContent $card = null,
    ): ReplyNode {
        return new ReplyNode(
            new \DateTimeImmutable($publishedAt),
            static fn (?\DateTimeImmutable $at): EntryCommentModel => new EntryCommentModel(
                new CommentAuthorModel('A', null, null, null),
                'https://bsky.app/profile/test/post/' . md5($html),
                $at,
                $html,
                true,
                new CommentEmbedsModel([], $card),
            ),
            $replies,
            null,
            true,
            null,
        );
    }
}
