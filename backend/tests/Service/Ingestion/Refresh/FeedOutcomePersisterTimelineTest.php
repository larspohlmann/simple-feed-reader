<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh;

use App\Entity\Entry;
use App\Entity\EntryGuid;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\ShareEnrichment;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\ShareKind;
use App\Enum\SourceFormat;
use App\Http\EntryJson;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntryQuery;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;
use App\Service\Ingestion\Refresh\FeedBodyParser;
use App\Service\Ingestion\Refresh\FeedOutcomePersister;
use App\Service\Ingestion\Refresh\Model\FeedOutcome;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Service\Social\Bluesky\Support\BlueskyTimelinePage;
use App\Service\Social\BlueskyPost\AppViewClient;
use App\Service\Social\BlueskyPost\Support\AtPostUri;
use App\Service\Social\Completion\Model\KnownSharesModel;
use App\Service\Social\Mastodon\Support\MastodonTimelinePage;
use App\Service\Social\Social\Model\TimelinePageModel;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\Bluesky;
use App\Tests\Support\DuplicateKeyViolation;
use App\Tests\Support\FakeAppView;
use App\Tests\Support\FakeReplyThreadSource;
use App\Tests\Support\FeedOutcomePersisters;
use App\Tests\Support\FlushFailingEntityManager;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\ReadsFixtures;
use App\Tests\Support\SelfThreadEnrichers;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/** @phpstan-import-type CompletedEntryRow from EntryJson */
final class FeedOutcomePersisterTimelineTest extends DbTestCase
{
    use ReadsFixtures;

    private const string TISCH = 'at://did:plc:qobvnkudcv3zlaklxxjduqoi/app.bsky.feed.post/3mxjuesq6v62t';
    private const string VIDEO_POST = 'at://did:plc:qobvnkudcv3zlaklxxjduqoi/app.bsky.feed.post/3mxhlfehxzi27';

    private const string HOME = 'social:bluesky:1:home';
    private const string ALICE = 'did:plc:alice';
    private const string BOB = 'did:plc:bob';
    private const string ROOT = 'at://did:plc:bob/app.bsky.feed.post/3root';
    private const string REPLY_ONE = 'at://did:plc:bob/app.bsky.feed.post/3replyone';
    private const string REPLY_TWO = 'at://did:plc:bob/app.bsky.feed.post/3replytwo';
    private const string REPLY_THREE = 'at://did:plc:bob/app.bsky.feed.post/3replythree';
    private const string REPLY_FOUR = 'at://did:plc:bob/app.bsky.feed.post/3replyfour';
    private const string REPLY_FIVE = 'at://did:plc:bob/app.bsky.feed.post/3replyfive';
    private const array POSTED_AT = [
        self::ROOT => '2026-10-10T16:00:00Z',
        self::REPLY_ONE => '2026-10-10T16:01:00Z',
        self::REPLY_TWO => '2026-10-10T16:02:00Z',
        self::REPLY_THREE => '2026-10-10T16:03:00Z',
        self::REPLY_FOUR => '2026-10-10T16:04:00Z',
        self::REPLY_FIVE => '2026-10-10T16:05:00Z',
    ];

    private MockClock $clock;
    private FakeAppView $appView;
    private FakeReplyThreadSource $threadSource;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-10-10 17:00:00', 'UTC');
        $this->appView = new FakeAppView();
        $this->appView->knowsFixture('external');
        $this->appView->knowsFixture('video');
        $this->threadSource = new FakeReplyThreadSource();
    }

    public function testATimelinePostEndsAsTheSameRssPostDoesOnceTheAppViewFilledIt(): void
    {
        $rssFeed = $this->feed('https://bsky.app/profile/did:plc:qobvnkudcv3zlaklxxjduqoi/rss', SourceFormat::XML);
        $timelineFeed = $this->feed('social:bluesky:1:home', SourceFormat::BLUESKY_API);
        $persister = $this->persister();
        $persister->persist(
            $rssFeed,
            FetchOutcomeModel::succeeded(FetchResponseModel::fetched(
                $rssFeed->getUrl(),
                false,
                $this->fixture('Bluesky/motherjones.rss'),
                null,
                null,
            )),
            $this->clock->now(),
        );
        $appViewCalls = \count($this->appView->requests);

        $result = $persister->storeTimeline(
            $timelineFeed,
            TimelinePageModel::fromEntries(
                $this->parsedMotherJones($rssFeed)->entries,
                KnownSharesModel::fromBlueskyPosts([
                    self::TISCH => Bluesky::post('external'),
                    self::VIDEO_POST => Bluesky::post('video'),
                ]),
                null,
            ),
            $this->clock->now(),
        );

        self::assertSame(FeedOutcome::Fetched, $result->outcome);
        self::assertSame(2, $result->entriesCreated);
        self::assertCount($appViewCalls, $this->appView->requests);
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count());
        foreach ([self::TISCH, self::VIDEO_POST] as $guid) {
            self::assertSame($this->stateOf($rssFeed, $guid), $this->stateOf($timelineFeed, $guid), $guid);
        }
    }

    public function testAPageThreadIsStoredAsLinkedEntries(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);

        $result = $this->persister()->storeTimeline($feed, $this->wholeThread(), $this->clock->now());

        self::assertSame(1, $result->entriesCreated);
        self::assertSame(
            [self::REPLY_ONE => self::ROOT, self::REPLY_TWO => self::REPLY_ONE, self::ROOT => null],
            $this->parentsOf($feed),
        );
        self::assertSame(
            [[[self::webUrl(self::REPLY_ONE), self::webUrl(self::REPLY_TWO)], 3]],
            $this->listedThreadsOf($feed),
        );
    }

    public function testAMastodonPageThreadIsListedWithEachPostsContent(): void
    {
        $feed = $this->feed('social:mastodon:1:home', SourceFormat::MASTODON_API);

        $result = $this->persister()->storeTimeline($feed, MastodonTimelinePage::fromStatuses([
            self::mastodonStatus('102', '101'),
            self::mastodonStatus('101', '100'),
            self::mastodonStatus('100'),
        ]), $this->clock->now());

        self::assertSame(1, $result->entriesCreated);
        self::assertSame([['<p>Status 101</p>', '<p>Status 102</p>']], $this->listedThreadHtmlOf($feed));
    }

    public function testOfTwoRepliesToTheSamePostTheOlderIsListed(): void
    {
        $feed = $this->feed('social:mastodon:1:home', SourceFormat::MASTODON_API);

        $this->persister()->storeTimeline($feed, MastodonTimelinePage::fromStatuses([
            self::mastodonStatus('102', '100'),
            self::mastodonStatus('101', '100'),
            self::mastodonStatus('100'),
        ]), $this->clock->now());

        self::assertSame([['<p>Status 101</p>']], $this->listedThreadHtmlOf($feed));
    }

    public function testARootWhoseRepliesAreNotOnThePageIsHandedToTheSelfThreadPass(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);
        $root = JsonNodeModel::fromValue(self::itemFields(self::ROOT, null, null, 1));

        $this->persister()->storeTimeline($feed, self::page([$root]), $this->clock->now());

        self::assertNotSame([], $this->threadSource->calls);
        foreach ($this->threadSource->calls as $call) {
            self::assertStringContainsString(self::ROOT, $call);
        }
    }

    public function testAThreadLinkedFromThePageIsNotReadAgain(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);

        $this->persister()->storeTimeline($feed, self::page([
            self::item(self::REPLY_TWO, self::ROOT, self::REPLY_ONE),
            JsonNodeModel::fromValue(self::itemFields(self::REPLY_ONE, self::ROOT, self::ROOT, 1)),
            JsonNodeModel::fromValue(self::itemFields(self::ROOT, null, null, 2)),
        ]), $this->clock->now());

        self::assertSame([], $this->threadSource->calls);
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count());
        self::assertSame(
            [self::REPLY_ONE => self::ROOT, self::REPLY_TWO => self::REPLY_ONE, self::ROOT => null],
            $this->parentsOf($feed),
        );
    }

    public function testAContinuationWhoseRepliesAreOffThePageIsNotReadForAThreadOfItsOwn(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);

        $this->persister()->storeTimeline($feed, self::page([
            JsonNodeModel::fromValue(self::itemFields(self::REPLY_ONE, self::ROOT, self::ROOT, 1)),
            JsonNodeModel::fromValue(self::itemFields(self::ROOT, null, null, 2)),
        ]), $this->clock->now());

        self::assertSame([], $this->threadSource->calls);
        self::assertSame(0, $this->entityManager->getRepository(ShareEnrichment::class)->count());
    }

    public function testAReplyToAStoredRootIsLinkedOnALaterPage(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);
        $persister = $this->persister();

        $persister->storeTimeline($feed, self::page([self::item(self::ROOT)]), $this->clock->now());
        $result = $persister->storeTimeline($feed, self::page([
            self::item(self::REPLY_ONE, self::ROOT, self::ROOT),
            self::item(self::ROOT),
        ]), $this->clock->now());
        $persister->storeTimeline($feed, $this->wholeThread(), $this->clock->now());

        self::assertSame(0, $result->entriesCreated);
        self::assertSame(
            [self::REPLY_ONE => self::ROOT, self::REPLY_TWO => self::REPLY_ONE, self::ROOT => null],
            $this->parentsOf($feed),
        );
        self::assertSame(
            [[[self::webUrl(self::REPLY_ONE), self::webUrl(self::REPLY_TWO)], 3]],
            $this->listedThreadsOf($feed),
        );
    }

    public function testASelfReplyWhoseRootIsNotStoredStaysItsOwnEntry(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);

        $result = $this->persister()->storeTimeline(
            $feed,
            self::page([self::item(self::REPLY_ONE, self::ROOT, self::ROOT)]),
            $this->clock->now(),
        );

        self::assertSame(1, $result->entriesCreated);
        self::assertSame([self::REPLY_ONE => null], $this->parentsOf($feed));
    }

    public function testALaggingPageServingADeletedReplyWithoutItsRootStoresNothing(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);
        $persisters = $this->persisters();
        $persisters->tombstones()->bury($feed->requireId(), [EntryGuid::hashGuid(self::REPLY_ONE)]);

        $result = $this->enriching($persisters)->storeTimeline(
            $feed,
            self::page([self::item(self::REPLY_ONE, self::ROOT, self::ROOT)]),
            $this->clock->now(),
        );

        self::assertSame(0, $result->entriesCreated);
        self::assertSame([], $this->parentsOf($feed));
    }

    public function testARedeliveredStoredReplyIsLinkedToItsParent(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);
        $persister = $this->persister();
        $persister->storeTimeline($feed, self::page([self::item(self::REPLY_ONE)]), $this->clock->now());

        $persister->storeTimeline($feed, $this->wholeThread(), $this->clock->now());

        self::assertSame(
            [self::REPLY_ONE => self::ROOT, self::REPLY_TWO => self::REPLY_ONE, self::ROOT => null],
            $this->parentsOf($feed),
        );
        self::assertSame(
            [[[self::webUrl(self::REPLY_ONE), self::webUrl(self::REPLY_TWO)], 3]],
            $this->listedThreadsOf($feed),
        );
    }

    public function testAFifthContinuationIsStoredButNotRendered(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);

        $this->persister()->storeTimeline($feed, self::page([
            self::item(self::REPLY_FIVE, self::ROOT, self::REPLY_FOUR),
            self::item(self::REPLY_FOUR, self::ROOT, self::REPLY_THREE),
            self::item(self::REPLY_THREE, self::ROOT, self::REPLY_TWO),
            self::item(self::REPLY_TWO, self::ROOT, self::REPLY_ONE),
            self::item(self::REPLY_ONE, self::ROOT, self::ROOT),
            self::item(self::ROOT),
        ]), $this->clock->now());

        self::assertCount(6, $this->parentsOf($feed));
        self::assertSame(
            [[
                array_map(self::webUrl(...), [self::REPLY_ONE, self::REPLY_TWO, self::REPLY_THREE, self::REPLY_FOUR]),
                6,
            ]],
            $this->listedThreadsOf($feed),
        );
    }

    public function testAContinuationsCardIsItsOwnAndRaisesTheRoot(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);
        $linkEmbed = ['post' => ['embed' => [
            '$type' => 'app.bsky.embed.external#view',
            'external' => ['uri' => 'https://example.com/story', 'title' => 'The story', 'description' => 'What.'],
        ]]];

        $replyFields = self::itemFields(self::REPLY_ONE, self::ROOT, self::ROOT);
        $replyWithCard = array_replace_recursive($replyFields, $linkEmbed);

        $this->persister()->storeTimeline($feed, self::page([
            JsonNodeModel::fromValue($replyWithCard),
            self::item(self::ROOT),
        ]), $this->clock->now());

        self::assertSame(ShareKind::Link, $this->entryOf($feed, self::ROOT)->getShareKind());
        self::assertSame(['https://example.com/story'], $this->cardUrlsOf($feed, self::REPLY_ONE));
        self::assertSame([], $this->cardUrlsOf($feed, self::ROOT));
    }

    public function testAPageWhoseSecondFlushFailsLeavesNoEntryBehind(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);
        $failing = new FlushFailingEntityManager(
            $this->entityManager,
            failingFlush: 2,
            thrown: DuplicateKeyViolation::exception(),
        );

        $result = $this->enriching($this->persisters()->flushingThrough($failing))
            ->storeTimeline($feed, $this->wholeThread(), $this->clock->now());

        self::assertSame(FeedOutcome::Aborted, $result->outcome);
        self::assertSame(0, $this->entityManager->getRepository(Entry::class)->count(['feed' => $feed]));
    }

    public function testACommittedPageForgetsItsLinkedEntriesInOneCall(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);
        $index = new RecordingSearchIndexWriter();

        $this->enriching($this->persisters()->indexingInto($index))
            ->storeTimeline($feed, $this->wholeThread(), $this->clock->now());

        self::assertCount(1, $index->forgets);
        self::assertCount(2, $index->forgets[0]);
    }

    public function testARolledBackPageForgetsNothing(): void
    {
        $feed = $this->feed(self::HOME, SourceFormat::BLUESKY_API);
        $index = new RecordingSearchIndexWriter();
        $failing = new FlushFailingEntityManager(
            $this->entityManager,
            failingFlush: 2,
            thrown: DuplicateKeyViolation::exception(),
        );

        $result = $this->enriching($this->persisters()->flushingThrough($failing)->indexingInto($index))
            ->storeTimeline($feed, $this->wholeThread(), $this->clock->now());

        self::assertSame(FeedOutcome::Aborted, $result->outcome);
        self::assertSame([], $index->forgets);
    }

    public function testAStoredFailureBacksTheFeedOffAndKeepsTheMessage(): void
    {
        $feed = $this->feed('social:mastodon:1:home', SourceFormat::MASTODON_API);

        $result = $this->persister()->storeFailure($feed, new \RuntimeException('The Mastodon instance answered 502.'));

        self::assertSame(FeedOutcome::Failed, $result->outcome);
        self::assertSame('The Mastodon instance answered 502.', $feed->getLastErrorMessage());
        self::assertSame(1, $feed->getConsecutiveFailures());
    }

    public function testAStoredThrottleOnlyMovesTheNextFetch(): void
    {
        $feed = $this->feed('social:mastodon:1:home', SourceFormat::MASTODON_API);

        $result = $this->persister()->storeThrottled($feed, 600);

        self::assertSame(FeedOutcome::Throttled, $result->outcome);
        self::assertSame(0, $feed->getConsecutiveFailures());
        self::assertSame('2026-10-10 17:10:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    private function persister(): FeedOutcomePersister
    {
        return $this->enriching($this->persisters());
    }

    private function persisters(): FeedOutcomePersisters
    {
        $selfThreads = SelfThreadEnrichers::build(
            $this->entityManager,
            $this->clock,
            $this->threadSource,
            new NullLogger(),
        );

        return FeedOutcomePersisters::fromContainer(self::getContainer(), $this->entityManager, $this->clock)
            ->foldingWith($selfThreads);
    }

    private function enriching(FeedOutcomePersisters $persisters): FeedOutcomePersister
    {
        $throttle = new HostThrottle(new ArrayAdapter(clock: $this->clock), $this->clock);

        return $persisters
            ->enrichingWith(PostEnrichers::build(
                $this->entityManager,
                $this->clock,
                new AppViewClient($this->appView, $throttle),
                new NullLogger(),
            ));
    }

    private function wholeThread(): TimelinePageModel
    {
        return self::page([
            self::item(self::REPLY_TWO, self::ROOT, self::REPLY_ONE),
            self::item(self::REPLY_ONE, self::ROOT, self::ROOT),
            self::item(self::ROOT),
        ]);
    }

    /** @param list<JsonNodeModel> $items */
    private static function page(array $items): TimelinePageModel
    {
        return BlueskyTimelinePage::fromItems($items, self::ALICE);
    }

    private static function item(string $uri, ?string $replyRoot = null, ?string $replyParent = null): JsonNodeModel
    {
        return JsonNodeModel::fromValue(self::itemFields($uri, $replyRoot, $replyParent));
    }

    /** @return array<string, mixed> */
    private static function itemFields(
        string $uri,
        ?string $replyRoot = null,
        ?string $replyParent = null,
        ?int $replyCount = null,
    ): array {
        $author = ['did' => self::BOB, 'viewer' => ['following' => 'at://did:plc:alice/app.bsky.graph.follow/1']];
        $isReply = $replyRoot !== null && $replyParent !== null;
        $reply = $isReply ? ['reply' => [
            'root' => ['uri' => $replyRoot, 'author' => $author],
            'parent' => ['uri' => $replyParent, 'author' => $author],
        ]] : [];
        $recordReply = $isReply
            ? ['reply' => ['root' => ['uri' => $replyRoot], 'parent' => ['uri' => $replyParent]]]
            : [];

        return $reply + [
            'post' => [
                'uri' => $uri,
                'author' => ['did' => self::BOB, 'handle' => 'bob.bsky.social', 'displayName' => 'Bob'],
                'record' => [
                    '$type' => 'app.bsky.feed.post',
                    'text' => 'Post ' . $uri,
                    'createdAt' => self::POSTED_AT[$uri],
                ] + $recordReply,
                'indexedAt' => self::POSTED_AT[$uri],
            ] + ($replyCount === null ? [] : ['replyCount' => $replyCount]),
        ];
    }

    private static function mastodonStatus(string $id, ?string $parentId = null): JsonNodeModel
    {
        return JsonNodeModel::fromValue([
            'id' => $id,
            'uri' => 'https://mastodon.example/users/bob/statuses/' . $id,
            'url' => 'https://mastodon.example/@bob/' . $id,
            'created_at' => sprintf('2026-10-10T16:%02d:00.000Z', (int) $id - 100),
            'content' => '<p>Status ' . $id . '</p>',
            'spoiler_text' => '',
            'in_reply_to_id' => $parentId,
            'in_reply_to_account_id' => $parentId === null ? null : '7',
            'account' => [
                'id' => '7',
                'acct' => 'bob',
                'display_name' => 'Bob',
                'url' => 'https://mastodon.example/@bob',
            ],
            'media_attachments' => [],
            'reblog' => null,
            'card' => null,
        ]);
    }

    private static function webUrl(string $uri): string
    {
        return (string) AtPostUri::webUrl($uri);
    }

    /** @return array<string, ?string> each entry's parent guid, by guid */
    private function parentsOf(Feed $feed): array
    {
        $parents = [];
        foreach ($this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]) as $entry) {
            $parents[$entry->getGuid()] = $entry->getParent()?->getGuid();
        }
        ksort($parents);

        return $parents;
    }

    /** @return list<array{list<?string>, int}> each listed entry's thread urls and length */
    private function listedThreadsOf(Feed $feed): array
    {
        return array_map(
            static fn (array $row): array => [
                array_map(static fn (array $post): ?string => $post['url'], $row['thread']),
                $row['threadLength'],
            ],
            $this->listedRowsOf($feed),
        );
    }

    /** @return list<list<string>> each listed entry's thread html */
    private function listedThreadHtmlOf(Feed $feed): array
    {
        return array_map(
            static fn (array $row): array => array_map(
                static fn (array $post): string => $post['html'],
                $row['thread'],
            ),
            $this->listedRowsOf($feed),
        );
    }

    /** @return list<CompletedEntryRow> */
    private function listedRowsOf(Feed $feed): array
    {
        $reader = new User('timeline-reader@example.com', $this->clock->now());
        $this->entityManager->persist($reader);
        $this->entityManager->persist(new Subscription($reader, $feed, $this->clock->now()));
        $this->entityManager->flush();

        $entryLists = self::getContainer()->get(EntryListRepository::class);
        $enricher = self::getContainer()->get(EntryListRowEnricher::class);
        $entryJson = self::getContainer()->get(EntryJson::class);
        self::assertInstanceOf(EntryListRepository::class, $entryLists);
        self::assertInstanceOf(EntryListRowEnricher::class, $enricher);
        self::assertInstanceOf(EntryJson::class, $entryJson);
        $rows = $entryLists->listForUser(new EntryQuery($reader->requireId()));

        return array_map(
            static fn (EntryListRow $row): array => $entryJson->completed($row),
            $enricher->enrich($rows, $reader->requireId()),
        );
    }

    private function entryOf(Feed $feed, string $guid): Entry
    {
        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed, 'guid.value' => $guid]);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    /** @return list<string> */
    private function cardUrlsOf(Feed $feed, string $guid): array
    {
        $entryId = $this->entryOf($feed, $guid)->requireId();
        $cards = PostEnrichers::linkCards($this->entityManager)->contentsByEntryIds([$entryId])[$entryId] ?? [];

        return array_map(static fn (LinkCardContent $card): string => $card->url, $cards);
    }

    private function parsedMotherJones(Feed $rssFeed): ParsedFeedModel
    {
        $bodyParser = self::getContainer()->get(FeedBodyParser::class);
        self::assertInstanceOf(FeedBodyParser::class, $bodyParser);

        return $bodyParser->parse($rssFeed, $this->fixture('Bluesky/motherjones.rss'));
    }

    private function feed(string $url, string $sourceFormat): Feed
    {
        $feed = new Feed($url);
        $feed->setSourceFormat($sourceFormat);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    /** @return array<string, mixed> */
    private function stateOf(Feed $feed, string $guid): array
    {
        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed, 'guid.value' => $guid]);
        self::assertInstanceOf(Entry::class, $entry);
        $cards = PostEnrichers::linkCards($this->entityManager)->contentsByEntryIds([$entry->requireId()]);

        return [
            'content' => $entry->getText()->getContentHtml(),
            'summary' => $entry->getText()->getSummary(),
            'shareKind' => $entry->getShareKind()?->value,
            'imageUrl' => $entry->getImageUrl(),
            'media' => serialize($entry->getMedia()),
            'cards' => serialize($cards[$entry->requireId()] ?? []),
        ];
    }
}
