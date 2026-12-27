<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Enum\TrendingWindow;
use App\Http\StoryCardJson;
use App\Http\TrendingJson;
use App\Repository\EntryListRow;
use App\Repository\EntryListRowMarks;
use App\Repository\EntryListRowSubscription;
use App\Service\Curation\Trending\Model\NewSourcesModel;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\StoryArticleModel;
use App\Service\Curation\Trending\Model\StoryArticlesModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\StoryLifespanModel;
use App\Service\Curation\Trending\Model\TrendingPageModel;
use App\Service\Curation\Trending\Model\TrendingStoryCardModel;
use App\Tests\Support\JsonMappers;
use PHPUnit\Framework\TestCase;

final class TrendingJsonTest extends TestCase
{
    public function testAStoryCarriesItsArticlesLeadFirst(): void
    {
        $card = new TrendingStoryCardModel(
            new StoryArticlesModel(
                new StoryArticleModel($this->row(501), [$this->row(601), $this->row(602)]),
                [new StoryArticleModel($this->row(502), []), new StoryArticleModel($this->row(503), [$this->row(603)])],
            ),
            self::rankedStory(outletCount: 4, newSourceCount: 0)->withMemberCount(24),
            false,
            true,
        );

        $page = (new TrendingJson(JsonMappers::entryJson(), new StoryCardJson()))
            ->page(new TrendingPageModel(TrendingWindow::Day, null, [$card]));
        $story = $page['stories'][0];

        self::assertSame(12, $story['id']);
        self::assertSame(4, $story['outletCount']);
        self::assertFalse($story['viewed']);
        self::assertSame(3, $story['shareCount']);
        self::assertSame(24, $story['memberCount']);
        self::assertTrue($story['followed']);
        self::assertFalse($story['rising']);
        self::assertSame('2031-05-14T08:00:00+00:00', $story['createdAt']);
        self::assertSame('2031-05-14T10:00:00+00:00', $story['lastAddedAt']);
        self::assertSame(501, $story['leadEntryId']);
        $articles = $story['articles'];
        self::assertIsList($articles);
        self::assertSame([501, 502, 503], array_column($articles, 'id'));
        self::assertIsArray($articles[0]);
        $shares = $articles[0]['shares'];
        self::assertIsArray($shares);
        self::assertSame([601, 602], array_column($shares, 'id'));
    }

    public function testARisingStorySaysSoAndCountsItsNewSources(): void
    {
        $story = $this->storyOf(self::rankedStory(outletCount: 5, newSourceCount: 4));

        self::assertTrue($story['rising']);
        self::assertSame(4, $story['newSourceCount']);
        self::assertSame('2031-05-14T08:00:00+00:00', $story['newSourcesSince']);
    }

    public function testAStoryThatIsNotRisingStillCountsItsNewSources(): void
    {
        $story = $this->storyOf(self::rankedStory(outletCount: 5, newSourceCount: 2));

        self::assertFalse($story['rising']);
        self::assertSame(2, $story['newSourceCount']);
    }

    public function testAStoryCarriesItsTitle(): void
    {
        $ranked = self::rankedStory(outletCount: 2, newSourceCount: 0)
            ->headed(new StoryHeadingModel('Hafenstreik in Hamburg', 'Die Arbeit ruht.'));
        $story = $this->storyOf($ranked);

        self::assertSame('Hafenstreik in Hamburg', $story['title']);
        self::assertSame('Die Arbeit ruht.', $story['synopsis']);
    }

    public function testAStoryWithoutStoredTitlesShowsItsLeadHeadline(): void
    {
        $ranked = self::rankedStory(outletCount: 2, newSourceCount: 0);

        $story = $this->storyOf($ranked);

        self::assertSame('Entry 501', $story['title']);
        self::assertNull($story['synopsis']);
    }

    public function testAStoryListsItsPostsWithoutAnArticle(): void
    {
        $ranked = self::rankedStory(outletCount: 2, newSourceCount: 0);
        $card = new TrendingStoryCardModel(
            new StoryArticlesModel(new StoryArticleModel($this->row(501), []), []),
            $ranked,
            false,
            false,
            [$this->row(701)],
        );

        $page = (new TrendingJson(JsonMappers::entryJson(), new StoryCardJson()))
            ->page(new TrendingPageModel(TrendingWindow::Day, null, [$card]));

        $posts = $page['stories'][0]['posts'];
        self::assertIsList($posts);
        self::assertSame([701], array_column($posts, 'id'));
        self::assertSame([], $this->storyOf($ranked)['posts']);
    }

    public function testEveryArticleAndShareKeepsTheEntryRowShape(): void
    {
        $card = new TrendingStoryCardModel(
            new StoryArticlesModel(new StoryArticleModel($this->row(501), [$this->row(601)]), []),
            self::rankedStory(outletCount: 2, newSourceCount: 0),
            false,
            false,
        );
        $entryRow = array_keys(JsonMappers::entryJson()->listRow($this->row(700)));

        $page = (new TrendingJson(JsonMappers::entryJson(), new StoryCardJson()))
            ->page(new TrendingPageModel(TrendingWindow::Day, null, [$card]));

        $articles = $page['stories'][0]['articles'];
        self::assertIsList($articles);
        $article = $articles[0];
        self::assertIsArray($article);
        self::assertSame([...$entryRow, 'shares'], array_keys($article));
        $shares = $article['shares'];
        self::assertIsArray($shares);
        self::assertIsArray($shares[0]);
        self::assertSame($entryRow, array_keys($shares[0]));
        self::assertSame([], array_intersect(['isFavorite', 'labels', 'myVote', 'score'], $entryRow));
        self::assertSame([], array_intersect(['isFavorite', 'labels', 'myVote', 'score'], array_keys($article)));
        self::assertSame([], array_intersect(['isFavorite', 'labels', 'myVote', 'score'], array_keys($shares[0])));
    }

    /** @return array<string, mixed> */
    private function storyOf(RankedStoryModel $ranked): array
    {
        $card = new TrendingStoryCardModel(
            new StoryArticlesModel(new StoryArticleModel($this->row(501), []), []),
            $ranked,
            false,
            false,
        );

        return (new TrendingJson(JsonMappers::entryJson(), new StoryCardJson()))
            ->page(new TrendingPageModel(TrendingWindow::Day, null, [$card]))['stories'][0];
    }

    private function row(int $id): EntryListRow
    {
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            "guid-$id",
            "https://example.com/$id",
            "Entry $id",
            new \DateTimeImmutable('2031-05-14T00:00:00Z'),
            new \DateTimeImmutable('2031-05-14T00:00:00Z'),
        );
        (new \ReflectionProperty(Entry::class, 'id'))->setValue($entry, $id);

        return new EntryListRow(
            $entry,
            new EntryListRowSubscription(1, 'Source'),
            new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: null,
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
                computedSortInstant: null,
            ),
            null,
        );
    }

    private static function rankedStory(int $outletCount, int $newSourceCount): RankedStoryModel
    {
        return new RankedStoryModel(
            12,
            $outletCount,
            new \DateTimeImmutable('2031-05-14 10:00:00'),
            new StoryLifespanModel(
                new \DateTimeImmutable('2031-05-14 08:00:00'),
                new \DateTimeImmutable('2031-05-14 10:00:00'),
            ),
            new NewSourcesModel($newSourceCount, new \DateTimeImmutable('2031-05-14 08:00:00')),
        );
    }
}
