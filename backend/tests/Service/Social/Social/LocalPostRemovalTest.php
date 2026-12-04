<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Social;

use App\Entity\Entry;
use App\Entity\EntryGuid;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Repository\PostRemovalRepository;
use App\Repository\RowIds;
use App\Repository\ThreadChainRepository;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Service\Social\Social\DeletedPostTombstones;
use App\Service\Social\Social\LocalPostRemoval;
use App\Service\Social\Social\Model\SocialCountsModel;
use App\Service\Social\Social\SocialCountsCache;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SocialRuleWiring;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class LocalPostRemovalTest extends DbTestCase
{
    use SeedsUsers;

    private const string STATUS_URL = 'https://mastodon.example/@alice/120';
    private const string STATUS_USERS_URL = 'https://mastodon.example/users/alice/statuses/120';
    private const string REPLY_URI = 'https://mastodon.example/users/alice/statuses/121';

    private DeletedPostTombstones $tombstones;
    private RecordingSearchIndexWriter $index;
    private SocialCountsCache $countsCache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tombstones = new DeletedPostTombstones(new ArrayAdapter(), new MockClock('2026-11-01 12:00:00'));
        $this->index = new RecordingSearchIndexWriter();
        $this->countsCache = new SocialCountsCache(new ArrayAdapter(), SocialRuleWiring::postAddresses());
    }

    public function testEveryCopyButASavedOneGoesAndEachIsBuriedInItsFeed(): void
    {
        $user = $this->user('local-removal@example.test');
        $profile = $this->feed('https://mastodon.example/@alice.rss');
        $home = $this->feed('https://other.example/@reader.rss');
        $saved = $this->feed(SavedFeedUrl::buildUrl($user->requireId(), SocialNetwork::Mastodon), SourceFormat::SAVED);
        $post = $this->copy($profile, self::STATUS_URL, 'hash-120');
        $copy = $this->copy($home, self::STATUS_USERS_URL, 'hash-120');
        $savedCopy = $this->copy($saved, 'saved:120', 'hash-120');
        $other = $this->copy($profile, 'https://mastodon.example/@alice/121', 'hash-121');
        $this->entityManager->persist(new EntryState($user, $post));
        $this->entityManager->flush();
        $ids = [$post->requireId(), $copy->requireId(), $savedCopy->requireId(), $other->requireId()];
        $this->countsCache->remember($post, new SocialCountsModel(1, 0, 0, null));

        $this->removal()->remove($post, []);

        $this->entityManager->clear();
        self::assertSame(
            [false, false, true, true],
            array_map(fn (int $id): bool => null !== $this->entityManager->find(Entry::class, $id), $ids),
        );
        self::assertSame([], $this->entityManager->getRepository(EntryState::class)->findAll());
        self::assertSame(
            [EntryGuid::hashGuid(self::STATUS_URL)],
            $this->tombstones->findBuriedHashes($profile->requireId()),
        );
        self::assertCount(1, $this->tombstones->findBuriedHashes($home->requireId()));
        self::assertSame([], $this->tombstones->findBuriedHashes($saved->requireId()));
        self::assertSame([[$ids[0], $ids[1]]], $this->index->forgets);
        self::assertNull($this->countsCache->find($post));
    }

    public function testTwoCopiesInOneFeedAreBothBuriedThere(): void
    {
        $feed = $this->feed('https://mastodon.example/@alice.rss');
        $post = $this->copy($feed, self::STATUS_URL, 'hash-120');
        $this->copy($feed, self::STATUS_USERS_URL, 'hash-120');

        $this->removal()->remove($post, []);

        self::assertSame(
            [EntryGuid::hashGuid(self::STATUS_URL), EntryGuid::hashGuid(self::STATUS_USERS_URL)],
            $this->tombstones->findBuriedHashes($feed->requireId()),
        );
    }

    public function testTheRepliesAreBuriedInEveryFeedThePostWasButTheSavedOne(): void
    {
        $user = $this->user('local-removal-replies@example.test');
        $profile = $this->feed('https://mastodon.example/@alice.rss');
        $home = $this->feed('https://other.example/@reader.rss');
        $saved = $this->feed(SavedFeedUrl::buildUrl($user->requireId(), SocialNetwork::Mastodon), SourceFormat::SAVED);
        $post = $this->copy($profile, self::STATUS_URL, 'hash-120');
        $this->copy($home, self::STATUS_USERS_URL, 'hash-120');
        $this->copy($saved, 'saved:120', 'hash-120');

        $this->removal()->remove($post, [self::REPLY_URI]);

        $reply = EntryGuid::hashGuid(self::REPLY_URI);
        $profileBuried = $this->tombstones->findBuriedHashes($profile->requireId());
        $homeBuried = $this->tombstones->findBuriedHashes($home->requireId());
        self::assertSame([EntryGuid::hashGuid(self::STATUS_URL), $reply], $profileBuried);
        self::assertSame([EntryGuid::hashGuid(self::STATUS_USERS_URL), $reply], $homeBuried);
        self::assertSame([], $this->tombstones->findBuriedHashes($saved->requireId()));
    }

    public function testAThreadGoesWithItsRootAndEachContinuationIsBuried(): void
    {
        $feed = $this->feed('https://mastodon.example/@alice.rss');
        $post = $this->copy($feed, self::STATUS_URL, 'hash-120');
        $continuation = $this->copy($feed, self::REPLY_URI, 'hash-121');
        $continuation->setParent($post);
        $this->entityManager->flush();
        $ids = [$post->requireId(), $continuation->requireId()];

        $this->removal()->remove($post, []);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Entry::class, $ids[1]));
        self::assertSame(
            [EntryGuid::hashGuid(self::STATUS_URL), EntryGuid::hashGuid(self::REPLY_URI)],
            $this->tombstones->findBuriedHashes($feed->requireId()),
        );
        self::assertSame([[$ids[1], $ids[0]]], $this->index->forgets);
    }

    public function testOnlyThisCopyLeavesTheOthersUnburied(): void
    {
        $home = $this->feed('social:mastodon:1:home', SourceFormat::MASTODON_API);
        $otherHome = $this->feed('social:mastodon:2:home', SourceFormat::MASTODON_API);
        $post = $this->copy($home, self::STATUS_URL, 'hash-120');
        $sibling = $this->copy($otherHome, self::STATUS_URL, 'hash-120');
        $ids = [$post->requireId(), $sibling->requireId()];

        $this->removal()->removeOnlyThisCopy($post);

        $this->entityManager->clear();
        self::assertSame(
            [false, true],
            array_map(fn (int $id): bool => null !== $this->entityManager->find(Entry::class, $id), $ids),
        );
        self::assertSame(
            [EntryGuid::hashGuid(self::STATUS_URL)],
            $this->tombstones->findBuriedHashes($home->requireId()),
        );
        self::assertSame([], $this->tombstones->findBuriedHashes($otherHome->requireId()));
        self::assertSame([[$ids[0]]], $this->index->forgets);
    }

    public function testAPostWithoutAUrlHashTakesOnlyItself(): void
    {
        $feed = $this->feed('https://mastodon.example/@alice.rss');
        $post = $this->copy($feed, self::STATUS_URL, null);
        $twin = $this->copy($feed, 'https://mastodon.example/@alice/122', null);
        $twinId = $twin->requireId();

        $this->removal()->remove($post, []);

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(Entry::class, $twinId));
    }

    private function removal(): LocalPostRemoval
    {
        return new LocalPostRemoval(
            new PostRemovalRepository($this->entityManager, $this->threadChains()),
            $this->threadChains(),
            $this->tombstones,
            EntryIndexers::with($this->index),
            $this->countsCache,
        );
    }

    private function threadChains(): ThreadChainRepository
    {
        return new ThreadChainRepository($this->entityManager, new RowIds($this->entityManager));
    }

    private function feed(string $url, string $sourceFormat = SourceFormat::XML): Feed
    {
        $feed = new Feed($url);
        $feed->setSourceFormat($sourceFormat);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    private function copy(Feed $feed, string $guid, ?string $urlHash): Entry
    {
        $now = new \DateTimeImmutable('2026-11-01 10:00:00');
        $entry = new Entry($feed, $guid, $guid, 'Post', $now, $now, $urlHash);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }
}
