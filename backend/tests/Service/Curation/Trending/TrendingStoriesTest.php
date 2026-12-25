<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\TrendingSnapshot;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\ReadingSettingsRepository;
use App\Repository\TrendingEntryRepository;
use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryRepository;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ReaderWindowModel;
use App\Service\Curation\Trending\Model\StoryArticleModel;
use App\Service\Curation\Trending\Model\TrendingStoryCardModel;
use App\Service\Curation\Trending\Model\TrendingTickReportModel;
use App\Service\Curation\Trending\ReaderWindows;
use App\Service\Curation\Trending\TrendingStories;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Tests\DbTestCase;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

final class TrendingStoriesTest extends DbTestCase
{
    use MutesEntries;

    private TrendingFixtures $fixtures;
    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = $this->user('trending-reader@example.com');
        $this->fixtures = (new TrendingFixtures($this->entityManager))->ownedBy($this->reader);
    }

    public function testAStoryShowsEachOfItsArticlesOnceLedByTheNewestWithAPicture(): void
    {
        [$alpha, $beta, $gamma] = $this->articleFeeds('alpha', 'beta', 'gamma');
        $social = $this->fixtures->feed('social', SocialNetwork::Bluesky);
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma, $social);
        $alphaOld = $this->fixtures->entry($alpha, 'Alpha old', '2031-05-14 08:00:00');
        $alphaNew = $this->fixtures->entry($alpha, 'Alpha new', '2031-05-14 10:00:00');
        $betaPictured = $this->fixtures->entry($beta, 'Beta', '2031-05-14 09:00:00');
        $betaPictured->getImage()->storeUnverified('https://img.example.com/beta.jpg', 800, 450);
        $gammaNewest = $this->fixtures->entry($gamma, 'Gamma', '2031-05-14 11:00:00');
        $post = $this->fixtures->entry($social, 'Post', '2031-05-14 07:00:00');
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 12:00:00',
            $alphaOld,
            $alphaNew,
            $betaPictured,
            $gammaNewest,
            $post,
        );

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertCount(1, $stories);
        self::assertSame($betaPictured->requireId(), $stories[0]->articles->lead->row->entry->requireId());
        self::assertSame(
            [$gammaNewest->requireId(), $alphaNew->requireId(), $alphaOld->requireId()],
            self::idsOf(self::otherRowsOf($stories[0])),
        );
        self::assertSame(
            3,
            $stories[0]->story->outletCount,
            'a post without a story card is no source',
        );
        self::assertFalse($stories[0]->viewed);
    }

    public function testWithoutAPictureTheNewestArticleLeads(): void
    {
        [$alpha, $beta, $gamma] = $this->articleFeeds('alpha', 'beta', 'gamma');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma);
        $older = $this->fixtures->entry($alpha, 'Older', '2031-05-14 08:00:00');
        $newest = $this->fixtures->entry($beta, 'Newest', '2031-05-14 10:00:00');
        $middle = $this->fixtures->entry($gamma, 'Middle', '2031-05-14 09:00:00');
        $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $older, $newest, $middle);

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertSame($newest->requireId(), $stories[0]->articles->lead->row->entry->requireId());
        self::assertSame([$middle->requireId(), $older->requireId()], self::idsOf(self::otherRowsOf($stories[0])));
    }

    public function testTheDayNeedsThreeOfTheReadersFeedsAndRanksWidestThenNewest(): void
    {
        [$alpha, $beta, $gamma, $social] = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma, $social);
        $four = $this->storyOf('2031-05-14 09:00:00', [$alpha, $beta, $gamma, $social]);
        $threeOlder = $this->storyOf('2031-05-14 10:00:00', [$alpha, $beta, $social]);
        $threeNewer = $this->storyOf('2031-05-14 11:00:00', [$alpha, $gamma, $social]);
        $threeOldest = $this->storyOf('2031-05-14 08:00:00', [$beta, $gamma, $social]);
        $threeEarliest = $this->storyOf('2031-05-14 07:00:00', [$alpha, $beta, $gamma]);
        $this->storyOf('2031-05-14 12:00:00', [$alpha, $beta]);

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertSame(
            [
                $four->requireId(),
                $threeNewer->requireId(),
                $threeOlder->requireId(),
                $threeOldest->requireId(),
                $threeEarliest->requireId(),
            ],
            array_map(fn (TrendingStoryCardModel $card): int => $this->storyIdOf($card), $stories),
        );
        self::assertSame([4, 3, 3, 3, 3], array_map(
            static fn (TrendingStoryCardModel $card): int => $card->story->outletCount,
            $stories,
        ));
    }

    public function testAStoryWithoutAnArticleTheReaderCanSeeIsLeftOut(): void
    {
        $socials = [
            $this->fixtures->feed('ann', SocialNetwork::Bluesky),
            $this->fixtures->feed('ben', SocialNetwork::Mastodon),
            $this->fixtures->feed('cat', SocialNetwork::Bluesky),
        ];
        $this->fixtures->subscribe($this->reader, ...$socials);
        $this->storyOf('2031-05-14 10:00:00', $socials);

        self::assertSame([], $this->storyRepository()->rankedForUser(
            $this->readerWindows()->loadWindow($this->reader->requireId(), TrendingWindow::Day),
            TrendingStories::MAX_STORIES,
        ));
        self::assertSame([], $this->storiesFor(TrendingWindow::Day));
    }

    public function testAStoryNeedsTwoArticleFeedsTheReaderFollowsAndPostsWithoutAStoryCardAddNothing(): void
    {
        [$alpha, $beta] = $this->articleFeeds('alpha', 'beta');
        $socials = [
            $this->fixtures->feed('ann', SocialNetwork::Bluesky),
            $this->fixtures->feed('ben', SocialNetwork::Mastodon),
        ];
        $this->fixtures->subscribe($this->reader, $alpha, $beta, ...$socials);
        $this->storyOf('2031-05-14 10:00:00', [$alpha, ...$socials]);

        self::assertSame([], $this->rankedDay());
        self::assertSame([], $this->storiesFor(TrendingWindow::Day));

        $covered = $this->storyOf('2031-05-14 11:00:00', [$alpha, $beta, ...$socials]);

        $ranked = $this->rankedDay();
        self::assertSame([$covered->requireId()], RankedStoryModel::collectStoryIds($ranked));
        self::assertSame([2], self::outletCountsOf($ranked));
    }

    public function testTheRankingIsCutAtTheLimit(): void
    {
        [$alpha, $beta, $gamma, $delta] = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma, $delta);
        $wider = $this->storyOf('2031-05-14 09:00:00', [$alpha, $beta, $gamma, $delta]);
        $this->storyOf('2031-05-14 10:00:00', [$alpha, $beta, $gamma]);

        $ranked = $this->rankedDay(1);

        self::assertSame([$wider->requireId()], RankedStoryModel::collectStoryIds($ranked));
        self::assertSame([4], self::outletCountsOf($ranked));
    }

    public function testTheListAndItsBadgeStopAtFifteenStories(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        for ($hour = 0; $hour < 16; ++$hour) {
            $this->storyOf(\sprintf('2031-05-14 %02d:30:00', $hour + 3), $feeds);
        }

        self::assertCount(15, $this->storiesFor(TrendingWindow::Day));
        self::assertSame(15, $this->stories()->countDayStories($this->reader));
    }

    public function testOnlyArticlesAndCardedPostsAreListedPerStory(): void
    {
        [$followed] = $this->articleFeeds('followed');
        $social = $this->fixtures->feed('social', SocialNetwork::Bluesky);
        $this->fixtures->subscribe($this->reader, $followed, $social);
        $article = $this->fixtures->entry($followed, 'Followed', '2031-05-14 08:00:00');
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $article,
            $this->fixtures->entry($social, 'Post', '2031-05-14 07:00:00'),
        );
        $otherStory = $this->storyOf('2031-05-14 11:00:00', [$followed]);

        self::assertSame(
            [$story->requireId() => [$article->requireId()]],
            $this->storyRepository()
                ->shownEntriesByStory(TrendingWindow::Day, [$story->requireId()])
                ->entryIdsByStory(),
        );
        self::assertSame([$otherStory->requireId()], array_keys(
            $this->storyRepository()
                ->shownEntriesByStory(TrendingWindow::Day, [$otherStory->requireId()])
                ->entryIdsByStory(),
        ));
        self::assertSame(
            [],
            $this->storyRepository()->shownEntriesByStory(TrendingWindow::Day, [])->entryIdsByStory(),
        );
    }

    public function testViewedStoriesAreLimitedToTheAskedStories(): void
    {
        [$alpha] = $this->articleFeeds('alpha');
        $this->fixtures->subscribe($this->reader, $alpha);
        $askedEntry = $this->fixtures->entry($alpha, 'Asked', '2031-05-14 08:00:00');
        $otherEntry = $this->fixtures->entry($alpha, 'Other', '2031-05-14 09:00:00');
        $asked = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $askedEntry);
        $this->fixtures->story(TrendingWindow::Day, '2031-05-14 11:00:00', $otherEntry);
        $this->markViewed($this->reader, $askedEntry);
        $this->markViewed($this->reader, $otherEntry);

        self::assertSame(
            [$asked->requireId()],
            $this->storyRepository()
                ->viewedStoryIds($this->reader->requireId(), TrendingWindow::Day, [$asked->requireId()]),
        );
    }

    public function testOutletsSharingOneArticleAreOneRowOfTheCard(): void
    {
        [$alpha, $beta, $gamma, $delta] = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma, $delta);
        $shared = 'https://news.example.com/shared-article';
        $first = $this->fixtures->article($alpha, 'Shared', '2031-05-14 08:00:00', $shared);
        $second = $this->fixtures->article($beta, 'Shared', '2031-05-14 09:00:00', $shared);
        $other = $this->fixtures->article($gamma, 'Other', '2031-05-14 07:00:00', 'https://other.example.com/a');
        $third = $this->fixtures->article($delta, 'Third', '2031-05-14 06:00:00', 'https://third.example.com/a');
        $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $first, $second, $other, $third);

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertCount(1, $stories);
        self::assertSame($second->requireId(), $stories[0]->articles->lead->row->entry->requireId());
        self::assertSame(
            [$other->requireId(), $third->requireId()],
            self::idsOf(self::otherRowsOf($stories[0])),
        );
        self::assertSame([], self::otherRowsOf($stories[0])[0]->duplicates);
        self::assertNotContains($first->requireId(), self::idsOf(self::otherRowsOf($stories[0])));
    }

    public function testAPostFoldsOntoTheOutletOfItsLinksHash(): void
    {
        [$alpha, $beta] = $this->articleFeeds('alpha', 'beta');
        $ann = $this->fixtures->feed('ann', SocialNetwork::Mastodon);
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $ann);
        $lead = $this->fixtures->article($alpha, 'Lead', '2031-05-14 09:00:00', 'https://alpha.example.com/lead');
        $second = $this->fixtures->entry($beta, 'Second', '2031-05-14 08:00:00');
        $post = $this->fixtures->linkShare($ann, '2031-05-14 10:00:00', new LinkCardContent(
            'https://alpha.example.com/lead?utm_source=social',
            'Lead',
            null,
            null,
            'Alpha',
        ));
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$lead, 'alpha.example.com'],
            [$second, 'beta.example.com'],
            [$post, 'alpha.example.com'],
        ]);

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertCount(1, $stories);
        self::assertSame($lead->requireId(), $stories[0]->articles->lead->row->entry->requireId());
        self::assertSame([$post->requireId()], self::idsOf($stories[0]->articles->lead->shares));
    }

    public function testAStoryShownOnlyThroughCopiesFoldedUnderAnotherStorysRowsIsCounted(): void
    {
        [$alpha, $beta, $gamma, $delta] = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma, $delta);
        $lead = 'https://news.example.com/lead';
        $second = 'https://news.example.com/second';
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->fixtures->article($alpha, 'Lead', '2031-05-14 09:00:00', $lead),
            $this->fixtures->article($beta, 'Second', '2031-05-14 09:00:00', $second),
        );
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:30:00',
            $this->fixtures->article($gamma, 'Lead', '2031-05-14 08:00:00', $lead),
            $this->fixtures->article($delta, 'Second', '2031-05-14 08:00:00', $second),
        );

        self::assertCount(2, $this->storiesFor(TrendingWindow::Day));
        self::assertSame(2, $this->stories()->countDayStories($this->reader));
    }

    public function testAListedCopyWithoutALinkKeepsItsOwnKey(): void
    {
        [$alpha, $beta] = $this->articleFeeds('alpha', 'beta');
        $ann = $this->fixtures->feed('ann', SocialNetwork::Mastodon);
        $ben = $this->fixtures->feed('ben', SocialNetwork::Mastodon);
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $ann, $ben);
        $lead = $this->fixtures->article($alpha, 'Lead', '2031-05-14 09:00:00', 'https://alpha.example.com/lead');
        $second = $this->fixtures->entry($beta, 'Second', '2031-05-14 08:00:00');
        $carded = $this->fixtures->article($ann, 'Look', '2031-05-14 10:00:00', 'https://social.example/@a/1');
        $copy = $this->fixtures->article($ben, 'Look', '2031-05-14 07:00:00', 'https://social.example/@a/1');
        $this->fixtures->flush();
        $this->entityManager->persist(new LinkCard($carded, 0, SharedLinks::of(
            $this->entityManager,
            new LinkCardContent('https://alpha.example.com/lead', 'Lead', null, null, 'Alpha'),
        )));
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$lead, 'alpha.example.com'],
            [$second, 'beta.example.com'],
            [$carded, 'alpha.example.com'],
            [$copy, 'alpha.example.com'],
        ]);

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertCount(1, $stories);
        self::assertContains($copy->requireId(), self::idsOf(self::otherRowsOf($stories[0])));
    }

    public function testFeedsCarryingTheSameArticleCountAsOneSource(): void
    {
        [$alpha, $beta, $gamma, $delta] = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma, $delta);
        $shared = 'https://news.example.com/syndicated';
        $original = $this->fixtures->article($alpha, 'Original', '2031-05-14 08:00:00', $shared);
        $syndicated = $this->fixtures->article($beta, 'Syndicated', '2031-05-14 09:00:00', $shared);
        $narrower = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 11:00:00',
            $original,
            $syndicated,
            $this->fixtures->entry($gamma, 'Gamma', '2031-05-14 10:00:00'),
            $this->fixtures->entry($delta, 'Delta', '2031-05-14 11:00:00'),
        );
        $wider = $this->storyOf('2031-05-14 09:00:00', [$alpha, $beta, $gamma, $delta]);

        $ranked = $this->rankedDay();

        self::assertSame(
            [$wider->requireId(), $narrower->requireId()],
            RankedStoryModel::collectStoryIds($ranked),
            'the newer story is narrower once its syndicated copy is counted once',
        );
        self::assertSame([4, 3], self::outletCountsOf($ranked));
    }

    public function testTheSameArticleInTwoFeedsIsNotTwoArticleFeeds(): void
    {
        [$alpha, $beta] = $this->articleFeeds('alpha', 'beta');
        $socials = [
            $this->fixtures->feed('ann', SocialNetwork::Bluesky),
            $this->fixtures->feed('ben', SocialNetwork::Mastodon),
        ];
        $this->fixtures->subscribe($this->reader, $alpha, $beta, ...$socials);
        $shared = 'https://news.example.com/one-article';
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->fixtures->article($alpha, 'Article', '2031-05-14 08:00:00', $shared),
            $this->fixtures->article($beta, 'Article', '2031-05-14 09:00:00', $shared),
            $this->fixtures->entry($socials[0], 'Post', '2031-05-14 09:30:00'),
            $this->fixtures->entry($socials[1], 'Post', '2031-05-14 10:00:00'),
        );

        self::assertSame([], $this->rankedDayStoryIdsOf($this->reader));
    }

    public function testEverySocialPostCountsEvenWhereTwoAccountsCarryTheSameOne(): void
    {
        [$alpha, $beta] = $this->articleFeeds('alpha', 'beta');
        $socials = [
            $this->fixtures->feed('ann', SocialNetwork::Bluesky),
            $this->fixtures->feed('ben', SocialNetwork::Bluesky),
        ];
        $this->fixtures->subscribe($this->reader, $alpha, $beta, ...$socials);
        $post = 'https://bsky.app/profile/someone/post/one';
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->fixtures->entry($alpha, 'Alpha', '2031-05-14 07:00:00'), null],
            [$this->fixtures->entry($beta, 'Beta', '2031-05-14 08:00:00'), null],
            [$this->fixtures->article($socials[0], 'Post', '2031-05-14 09:00:00', $post), 'shared.example'],
            [$this->fixtures->article($socials[1], 'Post', '2031-05-14 10:00:00', $post), 'shared.example'],
        ]);

        $ranked = $this->rankedDay();

        self::assertSame([4], self::outletCountsOf($ranked));
    }

    public function testACopyOfTheLeadFromAFeedOutsideTheStoryIsNoRowOfItsOwn(): void
    {
        [$alpha, $beta, $gamma, $delta] = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma, $delta);
        $url = 'https://news.example.com/lead-article';
        $lead = $this->fixtures->article($alpha, 'Lead', '2031-05-14 10:00:00', $url);
        $betaEntry = $this->fixtures->entry($beta, 'Beta', '2031-05-14 09:00:00');
        $gammaEntry = $this->fixtures->entry($gamma, 'Gamma', '2031-05-14 07:00:00');
        $this->fixtures->article($delta, 'Lead elsewhere', '2031-05-14 08:00:00', $url);
        $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $lead, $betaEntry, $gammaEntry);

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertSame($lead->requireId(), $stories[0]->articles->lead->row->entry->requireId());
        self::assertSame(
            [$betaEntry->requireId(), $gammaEntry->requireId()],
            self::idsOf(self::otherRowsOf($stories[0])),
        );
        self::assertSame(3, $stories[0]->story->outletCount);
    }

    public function testAStoryIsViewedOnceTheReaderOpenedAnyOfItsEntriesASocialOneIncluded(): void
    {
        [$alpha, $beta] = $this->articleFeeds('alpha', 'beta');
        $social = $this->fixtures->feed('social', SocialNetwork::Bluesky);
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $social);
        $post = $this->fixtures->entry($social, 'Post', '2031-05-14 07:00:00');
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->fixtures->entry($alpha, 'Alpha', '2031-05-14 08:00:00'),
            $this->fixtures->entry($beta, 'Beta', '2031-05-14 09:00:00'),
            $post,
        );
        $this->markViewed($this->reader, $post);

        self::assertTrue($this->storiesFor(TrendingWindow::Day)[0]->viewed);
    }

    public function testAnotherReadersViewDoesNotCount(): void
    {
        [$alpha, $beta, $gamma] = $this->articleFeeds('alpha', 'beta', 'gamma');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma);
        $opened = $this->fixtures->entry($alpha, 'Alpha', '2031-05-14 08:00:00');
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $opened,
            $this->fixtures->entry($beta, 'Beta', '2031-05-14 09:00:00'),
            $this->fixtures->entry($gamma, 'Gamma', '2031-05-14 09:30:00'),
        );
        $this->markViewed($this->user('someone-else@example.com'), $opened);

        self::assertFalse($this->storiesFor(TrendingWindow::Day)[0]->viewed);
    }

    public function testTheWeekNeedsFiveOfTheReadersFeedsAndShowsNoDayStory(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta', 'omega');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        $fives = [];
        for ($hour = 0; $hour < 5; ++$hour) {
            $fives[] = $this->storyOf(\sprintf('2031-05-14 %02d:00:00', 10 - $hour), $feeds, TrendingWindow::Week);
        }
        $this->storyOf('2031-05-14 11:00:00', \array_slice($feeds, 0, 4), TrendingWindow::Week);
        $this->storyOf('2031-05-14 12:00:00', $feeds);

        $stories = $this->storiesFor(TrendingWindow::Week);

        self::assertSame(
            array_map(static fn (TrendingStory $five): int => $five->requireId(), $fives),
            array_map(fn (TrendingStoryCardModel $card): int => $this->storyIdOf($card), $stories),
        );
    }

    public function testAStoryShownInTheDayIsLeftOutOfTheWeeksList(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta', 'omega');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        $this->storyInTheDayAndTheWeek($feeds);
        $earlier = $this->storyOf('2031-05-12 10:00:00', $feeds, TrendingWindow::Week);

        self::assertSame([$earlier->requireId()], $this->storyIdsFor(TrendingWindow::Week));
    }

    public function testASagaTheDayShowsStaysInTheWeekWithItsEarlierEvents(): void
    {
        $feeds = $this->subscribedFiveFeeds();
        $latestEvent = array_map(
            fn (Feed $feed): Entry => $this->fixtures->entry($feed, 'Latest event', '2031-05-14 10:00:00'),
            \array_slice($feeds, 0, 3),
        );
        $earlierEvent = array_map(
            fn (Feed $feed): Entry => $this->fixtures->entry($feed, 'Earlier event', '2031-05-11 10:00:00'),
            \array_slice($feeds, 3),
        );
        $saga = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', ...$latestEvent, ...$earlierEvent);
        $this->fixtures->place(TrendingWindow::Day, $saga, ...$latestEvent);

        self::assertSame([$saga->requireId()], $this->storyIdsFor(TrendingWindow::Day));
        self::assertSame([$saga->requireId()], $this->storyIdsFor(TrendingWindow::Week));
    }

    public function testAnOlderMemberTheReaderMutedKeepsADayStoryOutOfTheWeek(): void
    {
        $older = $this->olderMemberOfAShownDayStory();
        $this->muteEntry($this->reader, $older, $this->persistRule($this->reader, RuleConditionKind::Words, 'older'));

        self::assertSame([], $this->storyIdsFor(TrendingWindow::Week));
    }

    public function testACardCountsEveryMemberOfItsStoryNotOnlyTheWindows(): void
    {
        $this->olderMemberOfAShownDayStory();

        $card = $this->storiesFor(TrendingWindow::Day)[0];

        self::assertCount(2, self::otherRowsOf($card));
        self::assertSame(6, $card->story->memberCount);
    }

    public function testACardLeavesAMutedMemberOutOfItsCount(): void
    {
        $older = $this->olderMemberOfAShownDayStory();
        $this->muteEntry($this->reader, $older, $this->persistRule($this->reader, RuleConditionKind::Words, 'older'));

        self::assertSame(5, $this->storiesFor(TrendingWindow::Day)[0]->story->memberCount);
    }

    public function testAStoryWhoseEveryEntryTheReaderMutedIsNeitherShownNorCounted(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        $this->storyOf('2031-05-14 10:00:00', $feeds);
        $members = array_map(
            fn (Feed $feed): Entry => $this->fixtures->entry($feed, 'Muted story', '2031-05-14 08:00:00'),
            $feeds,
        );
        $this->fixtures->story(TrendingWindow::Day, '2031-05-14 08:00:00', ...$members);
        $rule = $this->persistRule($this->reader, RuleConditionKind::Words, 'muted');
        foreach ($members as $member) {
            $this->muteEntry($this->reader, $member, $rule);
        }

        self::assertCount(1, $this->storiesFor(TrendingWindow::Day));
        self::assertSame(1, $this->stories()->countDayStories($this->reader));
    }

    public function testAnOlderReplyKeepsADayStoryOutOfTheWeek(): void
    {
        $older = $this->olderMemberOfAShownDayStory();
        $older->setParent($this->fixtures->entry($older->getFeed(), 'Thread start', '2031-05-11 09:00:00'));
        $this->fixtures->flush();

        self::assertSame([], $this->storyIdsFor(TrendingWindow::Week));
    }

    public function testADayStoryTheReaderIsNotShownLeavesTheWeekAlone(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta', 'omega');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        $inANarrowDayStory = $this->fixtures->entry($feeds[0], 'Narrow', '2031-05-14 11:00:00');
        $narrowWeek = $this->storySharing($inANarrowDayStory, TrendingWindow::Week, \array_slice($feeds, 1));
        $this->fixtures->place(TrendingWindow::Day, $narrowWeek, $inANarrowDayStory);
        $this->fixtures->hide($this->reader, $this->storyInTheDayAndTheWeek($feeds));

        self::assertSame([], $this->rankedDayStoryIdsOf($this->reader));
        self::assertSame([$narrowWeek->requireId()], $this->storyIdsFor(TrendingWindow::Week));
    }

    public function testTheWeekCapCountsAfterTheExclusion(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta', 'omega');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        $excluded = $this->storyInTheDayAndTheWeek($feeds);
        for ($hour = 0; $hour < 15; ++$hour) {
            $this->storyOf(\sprintf('2031-05-13 %02d:30:00', $hour + 5), $feeds, TrendingWindow::Week);
        }

        $shown = $this->storyIdsFor(TrendingWindow::Week);

        self::assertCount(15, $shown);
        self::assertNotContains($excluded->requireId(), $shown);
    }

    public function testThePageCarriesTheWindowAndWhenItsSnapshotWasBuilt(): void
    {
        $this->entityManager->persist(new TrendingSnapshot(
            $this->reader,
            TrendingWindow::Day,
            new \DateTimeImmutable('2031-05-14 12:00:00'),
            10,
            10,
            0,
            5,
            1_000,
        ));
        $this->entityManager->flush();

        $day = $this->stories()->forReader($this->reader->requireId(), TrendingWindow::Day);
        $week = $this->stories()->forReader($this->reader->requireId(), TrendingWindow::Week);

        self::assertSame(TrendingWindow::Day, $day->window);
        self::assertSame('2031-05-14T12:00:00+00:00', $day->builtAt?->format(\DateTimeInterface::ATOM));
        self::assertNull($week->builtAt);
    }

    public function testThePageReportsTheTickAsItsBuildTime(): void
    {
        $this->recordTheDaysBuild();
        TrendingWiring::snapshots($this->entityManager)->recordTick(TrendingTickReportModel::nothingArrived(
            $this->reader->requireId(),
            new \DateTimeImmutable('2031-05-14 12:25:00', new \DateTimeZone('UTC')),
        ));

        $day = $this->stories()->forReader($this->reader->requireId(), TrendingWindow::Day);

        self::assertSame('2031-05-14T12:25:00+00:00', $day->builtAt?->format(\DateTimeInterface::ATOM));
    }

    public function testAStoryTheReaderHidStaysOutEvenOnceItGrows(): void
    {
        [$alpha, $beta, $gamma, $delta] = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma, $delta);
        $hidden = $this->storyOf('2031-05-14 10:00:00', [$alpha, $beta, $gamma]);
        $untouched = $this->storyOf('2031-05-14 07:00:00', [$alpha, $beta, $gamma]);
        $this->fixtures->hide($this->reader, $hidden);

        self::assertSame([$untouched->requireId()], $this->rankedDayStoryIdsOf($this->reader));

        $grown = $this->fixtures->entry($delta, 'Grown', '2031-05-14 11:00:00');
        $this->fixtures->join($hidden, '2031-05-14 11:00:00', $grown);
        $this->fixtures->place(TrendingWindow::Day, $hidden, $grown);

        self::assertSame([$untouched->requireId()], $this->rankedDayStoryIdsOf($this->reader));
    }

    public function testAThreeOutletStoryShowsToAFewActiveFeedsAndNotToOneHundredAndOneBesideFiveWiderStories(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        $story = $this->storyOf('2031-05-14 11:00:00', \array_slice($feeds, 0, 3));
        for ($hour = 0; $hour < 5; ++$hour) {
            $this->storyOf(\sprintf('2031-05-14 %02d:30:00', $hour + 5), $feeds);
        }

        self::assertContains($story->requireId(), $this->rankedDayStoryIdsOf($this->reader));
        self::assertSame(6, $this->stories()->countDayStories($this->reader));
        self::assertCount(6, $this->storiesFor(TrendingWindow::Day));

        $this->followFeedsPostingAt(97, '2031-05-13 12:00:00');
        $this->recordTheDaysBuild();

        self::assertNotContains($story->requireId(), $this->rankedDayStoryIdsOf($this->reader));
        self::assertNotContains($story->requireId(), $this->storyIdsFor(TrendingWindow::Day));
        self::assertSame(5, $this->stories()->countDayStories($this->reader));
        self::assertCount(5, $this->storiesFor(TrendingWindow::Day));
    }

    public function testFeedsThatPostedOnlyBeforeTheWindowAreNotActive(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        $story = $this->storyOf('2031-05-14 11:00:00', \array_slice($feeds, 0, 3));
        for ($hour = 0; $hour < 5; ++$hour) {
            $this->storyOf(\sprintf('2031-05-14 %02d:30:00', $hour + 5), $feeds);
        }

        $this->followFeedsPostingAt(97, '2031-05-13 11:59:59');
        $this->recordTheDaysBuild();

        self::assertSame(3, $this->minimumOutletsOf(TrendingWindow::Day));
        self::assertContains($story->requireId(), $this->rankedDayStoryIdsOf($this->reader));
    }

    public function testTheActiveFeedsAreTheReadersFeedsWithAnEntryInTheWindowEachCountedOnce(): void
    {
        [$twice, $stale] = $this->articleFeeds('twice', 'stale');
        $stranger = $this->fixtures->feedNobodyFollows('stranger');
        $this->fixtures->subscribe($this->reader, $twice, $stale);
        $this->fixtures->entry($twice, 'First', '2031-05-14 08:00:00');
        $this->fixtures->entry($twice, 'Second', '2031-05-14 09:00:00');
        $this->fixtures->entry($stale, 'Stale', '2031-05-13 08:00:00');
        $this->fixtures->entry($stranger, 'Stranger', '2031-05-14 08:00:00');
        $this->fixtures->flush();

        self::assertSame(1, (new TrendingEntryRepository($this->entityManager))->activeFeedCount(
            $this->reader->requireId(),
            new \DateTimeImmutable('2031-05-14 00:00:00'),
        ));
    }

    public function testAnEntryOfAHiddenStoryDoesNotMakeItsFeedActive(): void
    {
        [$hidden, $visible] = $this->articleFeeds('hidden', 'visible');
        $this->fixtures->subscribe($this->reader, $hidden, $visible);
        $hiddenEntry = $this->fixtures->entry($hidden, 'Hidden', '2031-05-14 08:00:00');
        $this->fixtures->entry($visible, 'Visible', '2031-05-14 09:00:00');
        $this->hideStoryOf($this->reader, $hiddenEntry);

        self::assertSame(1, $this->activeFeedCountOf($this->reader));
    }

    public function testAFeedWhoseOnlyWindowEntryAnotherReaderHidIsStillActive(): void
    {
        $feed = $this->fixtures->feed('shared');
        $this->fixtures->subscribe($this->reader, $feed);
        $entry = $this->fixtures->entry($feed, 'Shared', '2031-05-14 08:00:00');
        $this->hideStoryOf($this->user('other-reader@example.com'), $entry);

        self::assertSame(1, $this->activeFeedCountOf($this->reader));
    }

    public function testAFeedWithOneHiddenAndOneVisibleWindowEntryIsActive(): void
    {
        $feed = $this->fixtures->feed('mixed');
        $this->fixtures->subscribe($this->reader, $feed);
        $hiddenEntry = $this->fixtures->entry($feed, 'Hidden', '2031-05-14 08:00:00');
        $this->fixtures->entry($feed, 'Visible', '2031-05-14 09:00:00');
        $this->hideStoryOf($this->reader, $hiddenEntry);

        self::assertSame(1, $this->activeFeedCountOf($this->reader));
    }

    public function testTheMinimumRelaxesOneSourceAtATimeUntilFiveStoriesShow(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta', 'omega');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        $five = $this->storyOf('2031-05-14 10:00:00', $feeds, TrendingWindow::Week);
        $fourNewer = $this->storyOf('2031-05-14 09:00:00', \array_slice($feeds, 0, 4), TrendingWindow::Week);
        $fourOlder = $this->storyOf('2031-05-13 09:00:00', \array_slice($feeds, 1, 4), TrendingWindow::Week);
        $threeNewer = $this->storyOf('2031-05-14 08:00:00', \array_slice($feeds, 0, 3), TrendingWindow::Week);
        $threeOlder = $this->storyOf('2031-05-13 08:00:00', \array_slice($feeds, 2, 3), TrendingWindow::Week);
        $this->storyOf('2031-05-14 07:00:00', \array_slice($feeds, 0, 2), TrendingWindow::Week);
        $this->storyOf('2031-05-14 06:00:00', \array_slice($feeds, 0, 1), TrendingWindow::Week);

        self::assertSame(3, $this->minimumOutletsOf(TrendingWindow::Week));
        self::assertSame(
            [
                $five->requireId(),
                $fourNewer->requireId(),
                $fourOlder->requireId(),
                $threeNewer->requireId(),
                $threeOlder->requireId(),
            ],
            $this->storyIdsFor(TrendingWindow::Week),
        );
    }

    public function testFiveStoriesAtThePreferredMinimumKeepIt(): void
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta', 'omega');
        $this->fixtures->subscribe($this->reader, ...$feeds);
        for ($hour = 0; $hour < 5; ++$hour) {
            $this->storyOf(\sprintf('2031-05-14 %02d:30:00', $hour + 5), $feeds, TrendingWindow::Week);
        }
        $narrower = $this->storyOf('2031-05-14 11:00:00', \array_slice($feeds, 0, 4), TrendingWindow::Week);

        self::assertSame(5, $this->minimumOutletsOf(TrendingWindow::Week));
        self::assertCount(5, $this->storyIdsFor(TrendingWindow::Week));
        self::assertNotContains($narrower->requireId(), $this->storyIdsFor(TrendingWindow::Week));
    }

    public function testFewerThanFiveStoriesEvenAtTwoSourcesShowWhatTwoSourcesCarryAndNeverASingleSource(): void
    {
        [$alpha, $beta, $gamma] = $this->articleFeeds('alpha', 'beta', 'gamma');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma);
        $three = $this->storyOf('2031-05-14 09:00:00', [$alpha, $beta, $gamma]);
        $two = $this->storyOf('2031-05-14 10:00:00', [$alpha, $beta]);
        $this->storyOf('2031-05-14 11:00:00', [$gamma]);

        self::assertSame(2, $this->minimumOutletsOf(TrendingWindow::Day));
        self::assertSame([$three->requireId(), $two->requireId()], $this->storyIdsFor(TrendingWindow::Day));
    }

    public function testAHiddenStoryDoesNotCountTowardTheFive(): void
    {
        [$alpha, $beta, $gamma] = $this->articleFeeds('alpha', 'beta', 'gamma');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma);
        $hiddenEntry = $this->fixtures->entry($alpha, 'Hidden', '2031-05-14 11:00:00');
        $hidden = $this->storySharing($hiddenEntry, TrendingWindow::Day, [$beta, $gamma]);
        for ($hour = 0; $hour < 4; ++$hour) {
            $this->storyOf(\sprintf('2031-05-14 %02d:30:00', $hour + 5), [$alpha, $beta, $gamma]);
        }
        $two = $this->storyOf('2031-05-14 10:00:00', [$alpha, $beta]);
        $this->fixtures->hide($this->reader, $hidden);

        $shown = $this->storyIdsFor(TrendingWindow::Day);

        self::assertSame(2, $this->minimumOutletsOf(TrendingWindow::Day));
        self::assertCount(5, $shown);
        self::assertContains($two->requireId(), $shown);
        self::assertNotContains($hidden->requireId(), $shown);
    }

    public function testAnArticleCarriedByTwoFeedsIsStillOneSourceWhenTheMinimumRelaxes(): void
    {
        [$alpha, $beta, $gamma] = $this->articleFeeds('alpha', 'beta', 'gamma');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma);
        $three = $this->storyOf('2031-05-14 09:00:00', [$alpha, $beta, $gamma]);
        $shared = 'https://news.example.com/one-article-twice';
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->fixtures->article($alpha, 'Article', '2031-05-14 08:00:00', $shared),
            $this->fixtures->article($beta, 'Article', '2031-05-14 09:00:00', $shared),
        );

        self::assertSame(2, $this->minimumOutletsOf(TrendingWindow::Day));
        self::assertSame([$three->requireId()], $this->storyIdsFor(TrendingWindow::Day));
    }

    public function testACardListsThePostsThatLinkNoArticleNewestFirst(): void
    {
        $social = $this->fixtures->feed('social', SocialNetwork::Bluesky);
        $older = $this->fixtures->entry($social, 'Older post', '2031-05-14 07:00:00');
        $newer = $this->fixtures->entry($social, 'Newer post', '2031-05-14 09:00:00');
        $this->storyWithTwoArticlesAnd($older, $newer);

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertSame([$newer->requireId(), $older->requireId()], self::idsOf($stories[0]->posts));
        self::assertSame(2, $stories[0]->story->outletCount);
    }

    public function testAPostCopiedIntoSeveralTimelinesIsListedOnce(): void
    {
        $copies = array_map(
            fn (string $timeline): Entry => $this->fixtures->article(
                $this->fixtures->feed($timeline, SocialNetwork::Bluesky),
                'Post',
                '2031-05-14 07:00:00',
                'https://social.example/@poster/1',
            ),
            ['home', 'discover', 'local'],
        );
        $this->storyWithTwoArticlesAnd(...$copies);

        self::assertCount(1, $this->storiesFor(TrendingWindow::Day)[0]->posts);
    }

    public function testAnOldCopyOfTheNewestPostIsLeftOutAndTheOtherPostsStay(): void
    {
        $post = fn (string $timeline, string $date, string $url): Entry => $this->fixtures->article(
            $this->fixtures->feed($timeline, SocialNetwork::Bluesky),
            'Post',
            $date,
            $url,
        );
        $newest = $post('home', '2031-05-14 09:00:00', 'https://social.example/@ann/1');
        $middle = $post('discover', '2031-05-14 08:00:00', 'https://social.example/@ben/2');
        $oldCopy = $post('local', '2031-05-14 07:00:00', 'https://social.example/@ann/1');
        $this->storyWithTwoArticlesAnd($newest, $middle, $oldCopy);

        self::assertSame(
            [$newest->requireId(), $middle->requireId()],
            self::idsOf($this->storiesFor(TrendingWindow::Day)[0]->posts),
        );
    }

    public function testACrossPostIsListedOnce(): void
    {
        $crossPosts = array_map(
            fn (string $community): Entry => $this->crossPost(
                $community,
                'https://lemmy.example.com/post/' . $community,
                '2031-05-14 09:00:00',
            ),
            ['games', 'technology'],
        );
        $this->storyWithTwoArticlesAnd(...$crossPosts);

        self::assertCount(1, $this->storiesFor(TrendingWindow::Day)[0]->posts);
    }

    public function testTwoStoriesHoldingOneCrossPostEachListTheirOwnPost(): void
    {
        [$games, $technology] = array_map(
            fn (string $community): Entry => $this->crossPost(
                $community,
                'https://lemmy.example.com/post/' . $community,
                '2031-05-14 09:00:00',
            ),
            ['games', 'technology'],
        );
        [$alpha, $beta] = $this->articleFeeds('alpha', 'beta');
        $first = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->fixtures->entry($alpha, 'Alpha first', '2031-05-14 08:00:00'),
            $this->fixtures->entry($beta, 'Beta first', '2031-05-14 08:30:00'),
            $games,
        );
        $second = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 11:00:00',
            $this->fixtures->entry($alpha, 'Alpha second', '2031-05-14 09:00:00'),
            $this->fixtures->entry($beta, 'Beta second', '2031-05-14 09:30:00'),
            $technology,
        );

        $postsByStory = [];
        foreach ($this->storiesFor(TrendingWindow::Day) as $card) {
            $postsByStory[$this->storyIdOf($card)] = self::idsOf($card->posts);
        }

        self::assertEquals(
            [$first->requireId() => [$games->requireId()], $second->requireId() => [$technology->requireId()]],
            $postsByStory,
        );
    }

    #[DataProvider('plainCopyDates')]
    public function testACopyOfAPostThatSharesAnArticleIsNoPostOfItsOwn(string $plainCopyDate): void
    {
        $url = 'https://social.example/@poster/1';
        $home = $this->fixtures->feed('home', SocialNetwork::Bluesky);
        $discover = $this->fixtures->feed('discover', SocialNetwork::Bluesky);
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->fixtures->entry($this->fixtures->feed('alpha'), 'Alpha', '2031-05-14 08:00:00'), null],
            [$this->fixtures->entry($this->fixtures->feed('beta'), 'Beta', '2031-05-14 08:30:00'), null],
            [$this->fixtures->article($home, 'Post', '2031-05-14 08:00:00', $url), 'shared.example'],
            [$this->fixtures->article($discover, 'Post', $plainCopyDate, $url), null],
        ]);

        self::assertSame([], $this->storiesFor(TrendingWindow::Day)[0]->posts);
    }

    /** @return iterable<string, array{string}> */
    public static function plainCopyDates(): iterable
    {
        yield 'the plain copy older' => ['2031-05-14 07:00:00'];
        yield 'the plain copy newer' => ['2031-05-14 09:00:00'];
    }

    public function testACrossPostWithoutACardLeavesTheSharesAsTheyAre(): void
    {
        $url = 'https://news.example.com/storm';
        $alpha = $this->fixtures->article($this->fixtures->feed('alpha'), 'Alpha', '2031-05-14 09:30:00', $url);
        $beta = $this->fixtures->entry($this->fixtures->feed('beta'), 'Beta', '2031-05-14 08:30:00');
        $earlier = $this->crossPost('first', 'https://lemmy.example.com/post/1', '2031-05-14 07:00:00');
        $page = 'https://lemmy.example.com/post/2';
        $plainCopy = $this->crossPost('plain', $page, '2031-05-14 08:00:00');
        $sharingCopy = $this->fixtures->postCarrying(
            $this->fixtures->feed('carded', SocialNetwork::Lemmy),
            'Post',
            '2031-05-14 08:00:00',
            new LinkCardContent($url, 'Storm', null, null, 'news.example.com'),
            $page,
        );
        $sharingCopy->setPublishedAt(new \DateTimeImmutable('2031-05-14 08:00:00'));
        $item = $plainCopy->getCanonicalItem();
        self::assertNotNull($item);
        $sharingCopy->linkTo($item);
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$alpha, null],
            [$beta, null],
            [$earlier, null],
            [$plainCopy, null],
            [$sharingCopy, 'news.example.com'],
        ]);

        $stories = $this->storiesFor(TrendingWindow::Day);

        self::assertCount(1, $stories[0]->articles->lead->shares);
        self::assertSame([], $stories[0]->posts);
    }

    public function testAMutedPostIsNotListed(): void
    {
        $social = $this->fixtures->feed('social', SocialNetwork::Bluesky);
        $post = $this->fixtures->entry($social, 'Muted post', '2031-05-14 07:00:00');
        $this->storyWithTwoArticlesAnd($post);
        $this->muteEntry($this->reader, $post, $this->persistRule($this->reader, RuleConditionKind::Words, 'muted'));

        self::assertSame([], $this->storiesFor(TrendingWindow::Day)[0]->posts);
    }

    public function testAStoryWithOnlyPostsLeftHasNoCard(): void
    {
        $post = $this->fixtures->entry(
            $this->fixtures->feed('social', SocialNetwork::Bluesky),
            'Post',
            '2031-05-14 07:00:00',
        );
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->fixtures->entry($this->fixtures->feedNobodyFollows('alpha'), 'Alpha', '2031-05-14 08:00:00'),
            $this->fixtures->entry($this->fixtures->feedNobodyFollows('beta'), 'Beta', '2031-05-14 09:00:00'),
            $post,
        );

        self::assertCount(1, $this->rankedDay());
        self::assertSame([], $this->storiesFor(TrendingWindow::Day));
    }

    private function crossPost(string $community, string $page, string $publishedAt): Entry
    {
        $feed = $this->fixtures->feed($community, SocialNetwork::Lemmy);
        $post = $this->fixtures->article($feed, 'Post', $publishedAt, $page);
        $post->setPublishedAt(new \DateTimeImmutable($publishedAt));
        LemmyPostEntries::linkCrossPost($this->entityManager, $post, $page, 'one-cross-post');

        return $post;
    }

    private function storyWithTwoArticlesAnd(Entry ...$posts): void
    {
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->fixtures->entry($this->fixtures->feed('alpha'), 'Alpha', '2031-05-14 08:00:00'),
            $this->fixtures->entry($this->fixtures->feed('beta'), 'Beta', '2031-05-14 08:30:00'),
            ...$posts,
        );
    }

    private function activeFeedCountOf(User $user): int
    {
        return (new TrendingEntryRepository($this->entityManager))->activeFeedCount(
            $user->requireId(),
            new \DateTimeImmutable('2031-05-14 00:00:00'),
        );
    }

    /** Each new feed posts once at $effectiveDate; the clock stands at 2031-05-14 12:00, so a day reaches 05-13 12:00. */
    private function followFeedsPostingAt(int $count, string $effectiveDate): void
    {
        for ($index = 0; $index < $count; ++$index) {
            $feed = $this->fixtures->feed(\sprintf('active-%d', $index));
            $this->fixtures->subscribe($this->reader, $feed);
            $this->fixtures->entry($feed, 'Elsewhere', $effectiveDate);
        }
        $this->fixtures->flush();
    }

    /** The day's snapshot, recording the reader's active feeds as a build at 2031-05-14 12:00 would. */
    private function recordTheDaysBuild(): void
    {
        $builtAt = new \DateTimeImmutable('2031-05-14 12:00:00');
        $this->entityManager->persist(new TrendingSnapshot(
            $this->reader,
            TrendingWindow::Day,
            $builtAt,
            0,
            (new TrendingEntryRepository($this->entityManager))->activeFeedCount(
                $this->reader->requireId(),
                TrendingWindow::Day->startBefore($builtAt),
            ),
            0,
            0,
            0,
        ));
        $this->entityManager->flush();
    }

    private function hideStoryOf(User $user, Entry $entry): void
    {
        $this->fixtures->hide($user, $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $entry));
    }

    /**
     * One story of five feeds in the week, three of whose members the day places too, so the day shows it.
     *
     * @param list<Feed> $feeds
     */
    private function storyInTheDayAndTheWeek(array $feeds): TrendingStory
    {
        $members = [];
        foreach ($feeds as $index => $feed) {
            $members[] = $this->fixtures->entry($feed, 'Shared', \sprintf('2031-05-14 %02d:00:00', 11 - $index));
        }
        $story = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 11:00:00', ...$members);
        $this->fixtures->place(TrendingWindow::Day, $story, ...\array_slice($members, 0, 3));

        return $story;
    }

    /** An older member, placed in the week only, of a five-feed story the day shows; the reader follows the feeds. */
    private function olderMemberOfAShownDayStory(): Entry
    {
        $feeds = $this->subscribedFiveFeeds();

        return $this->olderWeekMember($this->storyInTheDayAndTheWeek($feeds), $feeds[0]);
    }

    /** @return list<Feed> */
    private function subscribedFiveFeeds(): array
    {
        $feeds = $this->articleFeeds('alpha', 'beta', 'gamma', 'delta', 'omega');
        $this->fixtures->subscribe($this->reader, ...$feeds);

        return $feeds;
    }

    /** A member from three days before the clock, placed in the story's week only. */
    private function olderWeekMember(TrendingStory $story, Feed $feed): Entry
    {
        $older = $this->fixtures->entry($feed, 'Older', '2031-05-11 10:00:00');
        $this->fixtures->join($story, '2031-05-11 10:00:00', $older);
        $this->fixtures->place(TrendingWindow::Week, $story, $older);

        return $older;
    }

    /**
     * @return list<int>
     *
     * @phpstan-impure reads the snapshot the test keeps changing
     */
    private function rankedDayStoryIdsOf(User $user): array
    {
        return RankedStoryModel::collectStoryIds($this->rankedDay(TrendingStories::MAX_STORIES, $user));
    }

    /**
     * @return list<RankedStoryModel>
     *
     * @phpstan-impure reads the snapshot the test keeps changing
     */
    private function rankedDay(int $limit = TrendingStories::MAX_STORIES, ?User $user = null): array
    {
        return $this->storyRepository()->rankedForUser(
            $this->dayOf(($user ?? $this->reader)->requireId()),
            $limit,
        );
    }

    /**
     * @param list<RankedStoryModel> $ranked
     *
     * @return list<int>
     */
    private static function outletCountsOf(array $ranked): array
    {
        return array_map(static fn (RankedStoryModel $story): int => $story->outletCount, $ranked);
    }

    /** @return list<int> */
    private function storyIdsFor(TrendingWindow $window): array
    {
        return array_map(
            static fn (TrendingStoryCardModel $card): int => $card->story->storyId,
            $this->storiesFor($window),
        );
    }

    /**
     * $shared, the newest member, and one older entry per other feed, last seen when $shared was published.
     *
     * @param list<Feed> $otherFeeds
     */
    private function storySharing(Entry $shared, TrendingWindow $window, array $otherFeeds): TrendingStory
    {
        $lastSeen = $shared->getEffectiveDate()->format('Y-m-d H:i:s');
        $members = [$shared];
        foreach ($otherFeeds as $index => $feed) {
            $published = $shared->getEffectiveDate()->modify(\sprintf('-%d hours', $index + 1));
            $members[] = $this->fixtures->entry($feed, 'Story entry', $published->format('Y-m-d H:i:s'));
        }

        return $this->fixtures->story($window, $lastSeen, ...$members);
    }

    /** @return list<TrendingStoryCardModel> */
    private function storiesFor(TrendingWindow $window): array
    {
        return $this->stories()->forReader($this->reader->requireId(), $window)->stories;
    }

    private function stories(): TrendingStories
    {
        $entryList = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $entryList);
        $enricher = self::getContainer()->get(EntryListRowEnricher::class);
        self::assertInstanceOf(EntryListRowEnricher::class, $enricher);
        $readingSettings = self::getContainer()->get(ReadingSettingsRepository::class);
        self::assertInstanceOf(ReadingSettingsRepository::class, $readingSettings);
        $storyEntries = self::getContainer()->get(TrendingStoryEntryListRepository::class);
        self::assertInstanceOf(TrendingStoryEntryListRepository::class, $storyEntries);

        return new TrendingStories(
            $this->storyRepository(),
            $this->readerWindows(),
            TrendingWiring::snapshots($this->entityManager),
            $entryList,
            $enricher,
            $readingSettings,
            TrendingWiring::follows($this->entityManager),
            $storyEntries,
        );
    }

    private function dayOf(int $userId): ReaderWindowModel
    {
        return $this->readerWindows()->loadWindow($userId, TrendingWindow::Day);
    }

    private function minimumOutletsOf(TrendingWindow $window): int
    {
        return $this->readerWindows()->loadWindow($this->reader->requireId(), $window)->minimumOutlets;
    }

    private function readerWindows(): ReaderWindows
    {
        return TrendingWiring::readerWindows($this->entityManager, new MockClock('2031-05-14 12:00:00', 'UTC'));
    }

    private function storyRepository(): TrendingStoryRepository
    {
        $storyRepository = $this->entityManager->getRepository(TrendingStory::class);
        self::assertInstanceOf(TrendingStoryRepository::class, $storyRepository);

        return $storyRepository;
    }

    /**
     * One article or post per feed, each published at the story's last-seen time minus its position in hours.
     *
     * @param list<Feed> $feeds
     */
    private function storyOf(
        string $lastSeen,
        array $feeds,
        TrendingWindow $window = TrendingWindow::Day,
    ): TrendingStory {
        $members = [];
        foreach ($feeds as $index => $feed) {
            $published = (new \DateTimeImmutable($lastSeen))->modify(\sprintf('-%d hours', $index));
            $members[] = $this->fixtures->entry($feed, 'Story entry', $published->format('Y-m-d H:i:s'));
        }

        return $this->fixtures->story($window, $lastSeen, ...$members);
    }

    /** @return list<Feed> */
    private function articleFeeds(string ...$names): array
    {
        return array_values(array_map(fn (string $name) => $this->fixtures->feed($name), $names));
    }

    private function storyIdOf(TrendingStoryCardModel $card): int
    {
        $storyId = $this->entityManager->getConnection()->fetchOne(
            'SELECT story_id FROM trending_story_entry WHERE entry_id = ?',
            [$card->articles->lead->row->entry->requireId()],
        );

        self::assertIsNumeric($storyId);

        return (int) $storyId;
    }

    private function user(string $email): User
    {
        $user = new User($email, new \DateTimeImmutable('2031-01-01 00:00:00'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function markViewed(User $user, Entry $entry): void
    {
        $state = new EntryState($user, $entry);
        $state->markViewed(new \DateTimeImmutable('2031-05-14 11:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return list<int>
     */
    private static function idsOf(array $rows): array
    {
        return array_map(static fn (EntryListRow $row): int => $row->entry->requireId(), $rows);
    }

    /** @return list<EntryListRow> the rows of the card's other articles, as the API lists them */
    private static function otherRowsOf(TrendingStoryCardModel $card): array
    {
        return array_map(
            static fn (StoryArticleModel $article): EntryListRow => $article->row,
            $card->articles->others,
        );
    }
}
