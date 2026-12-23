<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Pagination\EntryCursor;
use App\Repository\EntryListPage;
use App\Repository\EntryListRow;
use App\Repository\RelatedStoryEntryListRepository;
use App\Repository\RelatedStoryExclusion;
use App\Repository\RelatedStoryListQuery;
use App\Service\Curation\Trending\Model\RelatedStoryModel;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Tests\DbTestCase;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\StoredUserSettings;
use App\Tests\Support\TrendingFixtures;

final class RelatedStoryEntryListRepositoryTest extends DbTestCase
{
    private const string LINK = 'https://news.example/a';

    private TrendingFixtures $fixtures;
    private RelatedStoryEntryListRepository $related;
    private UrlNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new TrendingFixtures($this->entityManager);
        $this->related = self::getContainer()->get(RelatedStoryEntryListRepository::class);
        $this->normalizer = self::getContainer()->get(UrlNormalizer::class);
    }

    public function testFindEntryStoryIdsReadsEveryStoryOfTheReader(): void
    {
        $reader = $this->fixtures->reader('related-story-ids@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $feed = $fixtures->feed('alpha');
        $entry = $fixtures->entry($feed, 'Entry', '2031-05-14 08:00:00');
        $first = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $entry);
        $second = $fixtures->story(TrendingWindow::Week, '2031-05-14 09:00:00', $entry);

        self::assertEqualsCanonicalizing(
            [$first->requireId(), $second->requireId()],
            $this->related->findEntryStoryIds($reader->requireId(), $entry->requireId()),
        );
    }

    public function testStoryIdsByEntryAreNewestJoinFirst(): void
    {
        $reader = $this->fixtures->reader('related-ids-by-entry@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $feed = $fixtures->feed('alpha');
        $entry = $fixtures->entry($feed, 'Entry', '2031-05-14 08:00:00');
        $other = $fixtures->entry($feed, 'Other', '2031-05-14 08:00:00');
        $storyless = $fixtures->entry($feed, 'Storyless', '2031-05-14 08:00:00');
        $newerId = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $entry)->requireId();
        $olderId = $fixtures->story(TrendingWindow::Week, '2031-05-14 07:00:00', $entry, $other)->requireId();
        $tiedId = $fixtures->story(TrendingWindow::Week, '2031-05-14 07:00:00', $entry)->requireId();

        $storyIds = $this->related->findStoryIdsByEntry(
            $reader->requireId(),
            [$entry->requireId(), $other->requireId(), $storyless->requireId()],
        );

        self::assertEquals(
            [$entry->requireId() => [$newerId, $tiedId, $olderId], $other->requireId() => [$olderId]],
            $storyIds,
        );
    }

    public function testStoryIdsByEntryIgnoreAnotherReadersStory(): void
    {
        $reader = $this->fixtures->reader('related-ids-by-entry-mine@example.com');
        $other = $this->fixtures->reader('related-ids-by-entry-other@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Entry', '2031-05-14 08:00:00');
        $fixtures->storyOf($other, TrendingWindow::Day, '2031-05-14 09:00:00', $entry);

        self::assertSame([], $this->related->findStoryIdsByEntry($reader->requireId(), [$entry->requireId()]));
    }

    public function testStoryIdsByEntryAreEmptyWithTrendingSwitchedOff(): void
    {
        $reader = $this->fixtures->reader('related-ids-by-entry-off@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Entry', '2031-05-14 08:00:00');
        $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $entry);
        StoredUserSettings::reading($this->entityManager, $reader)->setTrendingEnabled(false);
        $this->entityManager->flush();

        self::assertSame([], $this->related->findStoryIdsByEntry($reader->requireId(), [$entry->requireId()]));
    }

    public function testStoryIdsByEntryOfNoEntriesAreEmpty(): void
    {
        $reader = $this->fixtures->reader('related-ids-by-entry-none@example.com');

        self::assertSame([], $this->related->findStoryIdsByEntry($reader->requireId(), []));
    }

    public function testFindLatestJoinedStoryPicksTheNewestJoin(): void
    {
        $reader = $this->fixtures->reader('related-latest@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Entry', '2031-05-14 08:00:00');
        $lowerId = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $entry)->requireId();
        $higherId = $fixtures->story(TrendingWindow::Week, '2031-05-14 07:00:00', $entry)->requireId();

        foreach ([[$lowerId, $higherId], [$higherId, $lowerId]] as $storyIds) {
            $story = $this->related->findLatestJoinedStory($reader->requireId(), $storyIds);

            self::assertSame($lowerId, $story?->storyId);
        }
    }

    public function testFindLatestJoinedStoryPrefersTheHigherIdOnATie(): void
    {
        $reader = $this->fixtures->reader('related-tie@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Entry', '2031-05-14 08:00:00');
        $first = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $entry);
        $second = $fixtures->story(TrendingWindow::Week, '2031-05-14 09:00:00', $entry);

        $story = $this->related->findLatestJoinedStory(
            $reader->requireId(),
            [$first->requireId(), $second->requireId()],
        );

        self::assertSame(max($first->requireId(), $second->requireId()), $story?->storyId);
    }

    public function testFindLatestJoinedStorySaysWhetherThisReaderFollowsIt(): void
    {
        $reader = $this->fixtures->reader('related-follows@example.com');
        $other = $this->fixtures->reader('related-follows-other@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Entry', '2031-05-14 08:00:00');
        $older = $fixtures->story(TrendingWindow::Day, '2031-05-14 07:00:00', $entry);
        $newer = $fixtures->story(TrendingWindow::Week, '2031-05-14 09:00:00', $entry);
        $storyIds = [$older->requireId(), $newer->requireId()];
        $userId = $reader->requireId();

        $fixtures->follow($reader, $older, '2031-05-14 10:00:00');
        self::assertFalse($this->latestStory($userId, $storyIds)->followed);

        $fixtures->follow($other, $newer, '2031-05-14 10:00:00');
        self::assertFalse($this->latestStory($userId, $storyIds)->followed);

        $fixtures->follow($reader, $newer, '2031-05-14 10:00:00');
        self::assertTrue($this->latestStory($userId, $storyIds)->followed);
    }

    public function testFindLatestJoinedStoryIgnoresAnotherReadersStory(): void
    {
        $reader = $this->fixtures->reader('related-latest-mine@example.com');
        $other = $this->fixtures->reader('related-latest-other@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Entry', '2031-05-14 08:00:00');
        $mine = $fixtures->story(TrendingWindow::Day, '2031-05-14 07:00:00', $entry)->requireId();
        $theirs = $fixtures->storyOf($other, TrendingWindow::Day, '2031-05-14 09:00:00', $entry)->requireId();

        self::assertSame($mine, $this->latestStory($reader->requireId(), [$mine, $theirs])->storyId);
    }

    public function testFindLatestJoinedStoryFindsNoneWithoutStories(): void
    {
        $reader = $this->fixtures->reader('related-latest-none@example.com');

        self::assertNull($this->related->findLatestJoinedStory($reader->requireId(), []));
    }

    public function testAnotherReadersStoryIsIgnored(): void
    {
        $reader = $this->fixtures->reader('related-mine@example.com');
        $other = $this->fixtures->reader('related-other@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Entry', '2031-05-14 08:00:00');
        $mine = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $entry);
        $theirs = $fixtures->storyOf($other, TrendingWindow::Day, '2031-05-14 09:00:00', $entry);

        $ids = $this->related->findEntryStoryIds($reader->requireId(), $entry->requireId());

        self::assertSame([$mine->requireId()], $ids);
        self::assertNotContains($theirs->requireId(), $ids);
    }

    public function testFindLinkStoryIdsMatchesASharedLinkAndAnArticleUrl(): void
    {
        $reader = $this->fixtures->reader('related-link-ids@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $feed = $fixtures->feed('alpha');
        $post = $fixtures->postSharing($feed, 'Post', '2031-05-14 08:00:00', self::LINK);
        $article = $fixtures->article($feed, 'Article', '2031-05-14 08:30:00', self::LINK);
        $unrelated = $fixtures->entry($feed, 'Unrelated', '2031-05-14 08:40:00');
        $first = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $post);
        $second = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $article);
        $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $unrelated);

        self::assertEqualsCanonicalizing(
            [$first->requireId(), $second->requireId()],
            $this->related->findLinkStoryIds($reader->requireId(), $this->linkHash()),
        );
    }

    public function testListMembersIsTheUnionNewestFirst(): void
    {
        $query = $this->twoStories();

        self::assertSame(['Three', 'Two', 'One'], $this->titles($this->related->listMembers($query)));
        self::assertSame(3, $this->related->countMembers($query));
    }

    public function testAMemberOfTwoStoriesListsOnce(): void
    {
        $reader = $this->fixtures->reader('related-once@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $shared = $fixtures->entry($fixtures->feed('alpha'), 'Shared', '2031-05-14 08:00:00');
        $first = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $shared);
        $second = $fixtures->story(TrendingWindow::Week, '2031-05-14 09:00:00', $shared);
        $query = $this->buildQuery($reader, [$first->requireId(), $second->requireId()]);

        self::assertSame(['Shared'], $this->titles($this->related->listMembers($query)));
        self::assertSame(1, $this->related->countMembers($query));
    }

    public function testTheArticlesOwnCopiesAreExcluded(): void
    {
        $reader = $this->fixtures->reader('related-copies@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $url = 'https://news.example/read';
        $read = $fixtures->article($fixtures->feed('alpha'), 'Read', '2031-05-14 08:00:00', $url);
        $copy = $fixtures->article($fixtures->feed('beta'), 'Read copy', '2031-05-14 08:10:00', $url);
        $other = $fixtures->article($fixtures->feed('gamma'), 'Other', '2031-05-14 08:20:00', 'https://news.example/o');
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $read, $copy, $other);
        $exclusion = $this->related->readEntryExclusion($read->requireId());
        $query = new RelatedStoryListQuery($reader->requireId(), [$story->requireId()], $exclusion);

        self::assertSame(['Other'], $this->titles($this->related->listMembers($query)));
        self::assertSame(1, $this->related->countMembers($query));
    }

    public function testReadEntryExclusionOfAnUnknownIdIsEmpty(): void
    {
        $exclusion = $this->related->readEntryExclusion(999_999);

        self::assertSame(999_999, $exclusion->entryId);
        self::assertNull($exclusion->urlHash);
        self::assertNull($exclusion->itemId);
        self::assertNull($exclusion->crossPostHash);
    }

    public function testALinksPostsAndArticleAreExcluded(): void
    {
        $reader = $this->fixtures->reader('related-link@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $feed = $fixtures->feed('alpha');
        $post = $fixtures->postSharing($feed, 'Post', '2031-05-14 08:00:00', self::LINK);
        $article = $fixtures->article($feed, 'Article', '2031-05-14 08:10:00', self::LINK);
        $third = $fixtures->article($feed, 'Third', '2031-05-14 08:20:00', 'https://news.example/third');
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $post, $article, $third);
        $exclusion = $this->related->readLinkExclusion($this->linkHash());
        $query = new RelatedStoryListQuery($reader->requireId(), [$story->requireId()], $exclusion);

        self::assertNotNull($exclusion->sharedLinkId);
        self::assertSame(['Third'], $this->titles($this->related->listMembers($query)));
        self::assertSame(1, $this->related->countMembers($query));
    }

    public function testACopyThroughTheSameCanonicalItemIsExcluded(): void
    {
        $reader = $this->fixtures->reader('related-item-copy@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        [$read, $copy] = LemmyPostEntries::persistCopies(
            $this->entityManager,
            $fixtures->feed('local', SocialNetwork::Lemmy),
            $fixtures->feed('all', SocialNetwork::Lemmy),
        );
        $other = $fixtures->article($fixtures->feed('gamma'), 'Other', '2031-05-14 08:20:00', 'https://news.example/o');
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $read, $copy, $other);
        $exclusion = $this->related->readEntryExclusion($read->requireId());
        $query = new RelatedStoryListQuery($reader->requireId(), [$story->requireId()], $exclusion);

        self::assertNotNull($exclusion->itemId);
        self::assertNull($exclusion->urlHash);
        self::assertSame(['Other'], $this->titles($this->related->listMembers($query)));
        self::assertSame(1, $this->related->countMembers($query));
    }

    public function testACrossPostOfTheArticleIsExcluded(): void
    {
        $reader = $this->fixtures->reader('related-cross-post@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $read = LemmyPostEntries::persistPost(
            $this->entityManager,
            $fixtures->feed('games', SocialNetwork::Lemmy),
            'https://lemmy.example/post/games',
            '2031-05-14 08:00:00',
        );
        $crossPost = LemmyPostEntries::persistPost(
            $this->entityManager,
            $fixtures->feed('retrogaming', SocialNetwork::Lemmy),
            'https://lemmy.example/post/retrogaming',
            '2031-05-14 08:30:00',
        );
        $read->getCanonicalItem()?->recordCrossPostHash('cross-post-hash');
        $crossPost->getCanonicalItem()?->recordCrossPostHash('cross-post-hash');
        $other = $fixtures->article($fixtures->feed('gamma'), 'Other', '2031-05-14 08:20:00', 'https://news.example/o');
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $read, $crossPost, $other);
        $exclusion = $this->related->readEntryExclusion($read->requireId());
        $query = new RelatedStoryListQuery($reader->requireId(), [$story->requireId()], $exclusion);

        self::assertSame('cross-post-hash', $exclusion->crossPostHash);
        self::assertSame(['Other'], $this->titles($this->related->listMembers($query)));
        self::assertSame(1, $this->related->countMembers($query));
    }

    public function testAnExcludedCopyNeverHidesASurvivorInTheCollapse(): void
    {
        $reader = $this->fixtures->reader('related-collapse@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $url = 'https://news.example/read';
        $read = $fixtures->article($fixtures->feed('alpha'), 'Read', '2031-05-14 08:00:00', $url);
        $copy = $fixtures->article($fixtures->feed('beta'), 'Read copy', '2031-05-14 08:10:00', $url);
        $survivor = $fixtures->article(
            $fixtures->feed('gamma'),
            'Survivor',
            '2031-05-14 08:20:00',
            'https://news.example/s',
        );
        $this->entityManager->persist(LemmyPostEntries::linkItem($copy, 'https://lemmy.example/post/shared'));
        $survivor->linkTo($copy->getCanonicalItem() ?? self::fail('The copy has no item.'));
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $read, $copy, $survivor);
        $exclusion = $this->related->readEntryExclusion($read->requireId());
        $query = new RelatedStoryListQuery($reader->requireId(), [$story->requireId()], $exclusion);

        self::assertLessThan($survivor->requireId(), $copy->requireId());
        self::assertSame(['Survivor'], $this->titles($this->related->listMembers($query)));
        self::assertSame(1, $this->related->countMembers($query));
    }

    public function testALinkExclusionKeepsAMemberOfASecondStoryThatNoLongerCarriesTheLink(): void
    {
        $reader = $this->fixtures->reader('related-link-second-story@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $feed = $fixtures->feed('alpha');
        $post = $fixtures->postSharing($feed, 'Post', '2031-05-14 08:00:00', self::LINK);
        $first = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $post);
        $second = $fixtures->story(TrendingWindow::Week, '2031-05-14 09:00:00', $post);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE trending_story_entry SET shared_link_id = NULL WHERE story_id = ?',
            [$second->requireId()],
        );
        $exclusion = $this->related->readLinkExclusion($this->linkHash());
        $query = new RelatedStoryListQuery(
            $reader->requireId(),
            [$first->requireId(), $second->requireId()],
            $exclusion,
        );

        self::assertSame(['Post'], $this->titles($this->related->listMembers($query)));
        self::assertSame(1, $this->related->countMembers($query));
    }

    public function testListMembersPagesWithTheCursor(): void
    {
        $all = $this->twoStories();
        $first = $this->related->listMembers($this->withPage($all, new EntryListPage(limit: 2)));
        $last = $first[1];
        $cursor = new EntryCursor($all->page->ordering()->sort->requireInstant($last), $last->entry->requireId());
        $second = $this->related->listMembers($this->withPage($all, new EntryListPage($cursor, 2)));

        self::assertSame(['Three', 'Two'], $this->titles($first));
        self::assertSame(['One'], $this->titles($second));
    }

    /** @param list<int> $storyIds */
    private function latestStory(int $userId, array $storyIds): RelatedStoryModel
    {
        $story = $this->related->findLatestJoinedStory($userId, $storyIds);
        self::assertNotNull($story);

        return $story;
    }

    private function linkHash(): string
    {
        $hash = $this->normalizer->hash(self::LINK);
        self::assertNotNull($hash);

        return $hash;
    }

    private function twoStories(): RelatedStoryListQuery
    {
        $reader = $this->fixtures->reader('related-union@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $feed = $fixtures->feed('alpha');
        $first = $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 11:00:00',
            $fixtures->entry($feed, 'One', '2031-05-14 08:00:00'),
            $fixtures->entry($feed, 'Two', '2031-05-14 09:00:00'),
        );
        $second = $fixtures->story(
            TrendingWindow::Week,
            '2031-05-14 11:00:00',
            $fixtures->entry($feed, 'Three', '2031-05-14 10:00:00'),
        );

        return $this->buildQuery($reader, [$first->requireId(), $second->requireId()]);
    }

    /** @param non-empty-list<int> $storyIds */
    private function buildQuery(User $reader, array $storyIds): RelatedStoryListQuery
    {
        return new RelatedStoryListQuery(
            $reader->requireId(),
            $storyIds,
            new RelatedStoryExclusion(null, null, null, null, null),
        );
    }

    private function withPage(RelatedStoryListQuery $query, EntryListPage $page): RelatedStoryListQuery
    {
        return new RelatedStoryListQuery($query->userId, $query->storyIds, $query->exclusion, $page);
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return list<string>
     */
    private function titles(array $rows): array
    {
        return array_map(static fn (EntryListRow $row): string => $row->entry->getTitle(), $rows);
    }
}
