<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\InclusionChange;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\Subscription;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\FeedLanguage;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Repository\TrendingStoryRepository;
use App\Service\Curation\Trending\Exception\TrendingStoryNotFoundException;
use App\Service\Curation\Trending\Model\NewSourcesModel;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ReaderWindowModel;
use App\Service\Curation\Trending\Model\ShorterWindowStoriesModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\StoryHeadlineModel;
use App\Service\Curation\Trending\Model\StoryMergeModel;
use App\Service\Curation\Trending\Model\StoryTitleCutoffsModel;
use App\Service\Curation\Trending\TrendingStories;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\Clock\MockClock;

final class TrendingStoryRepositoryTest extends DbTestCase
{
    private const string POST = 'https://social.example/@poster/1';
    private const string OTHER_POST = 'https://social.example/@other/1';
    private const string SAME_POSTERS_OTHER_POST = 'https://social.example/@poster/2';
    private const string MEMBER_DATE = '2031-05-14 09:00:00';
    private const string BEFORE_THE_RISE = '2031-05-14 08:00:00';
    private const string RISING_SINCE = '2031-05-14 10:00:00';
    private const string SINCE_THE_RISE = '2031-05-14 10:30:00';

    private TrendingFixtures $fixtures;
    private User $reader;
    private int $weekStories = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = new User('sites-reader@example.com', new \DateTimeImmutable('2031-01-01 00:00:00'));
        $this->entityManager->persist($this->reader);
        $this->fixtures = (new TrendingFixtures($this->entityManager))->ownedBy($this->reader);
    }

    public function testOneArticleFeedAndAPostSharingAnotherSiteAreTwoSources(): void
    {
        $story = $this->storyOf([
            [$this->articleFeed('outlet'), 'outlet.example'],
            [$this->socialFeed('ann'), 'other.example'],
        ]);

        self::assertSame([$story->requireId()], $this->shownStoryIds());
    }

    public function testOneArticleFeedAndAPostSharingItsSiteAreOneSource(): void
    {
        $this->storyOf([
            [$this->articleFeed('outlet'), 'outlet.example'],
            [$this->socialFeed('ann'), 'outlet.example'],
        ]);

        self::assertSame([], $this->shownStoryIds());
    }

    public function testFeedsOfOneSiteCountAsOneSource(): void
    {
        $this->storyOf([
            [$this->articleFeed('broadcaster'), 'example-broadcaster.de'],
            [$this->articleFeed('broadcaster-news'), 'example-broadcaster.de'],
            [$this->articleFeed('broadcaster-sport'), 'example-broadcaster.de'],
            [$this->articleFeed('paper'), 'other-paper.de'],
        ]);

        self::assertSame([2], array_column($this->shownStoriesAndSources(), 1));
    }

    public function testAnArticleWithoutASiteCountsByItsFeed(): void
    {
        $this->storyOf([
            [$this->articleFeed('first'), null],
            [$this->articleFeed('second'), null],
        ]);

        self::assertSame([2], array_column($this->shownStoriesAndSources(), 1));
    }

    public function testEqualCoverageRanksTheStoryWithMoreSharesFirst(): void
    {
        $plain = $this->storyOf([
            [$this->articleFeed('plain-one'), 'one.example'],
            [$this->articleFeed('plain-two'), 'two.example'],
        ]);
        $shared = $this->storyOf([
            [$this->articleFeed('shared-one'), 'one.example'],
            [$this->articleFeed('shared-two'), 'two.example'],
            [$this->socialFeed('ann'), 'one.example'],
            [$this->socialFeed('ben'), 'two.example'],
        ], '2031-05-14 08:00:00');

        self::assertSame([$shared->requireId(), $plain->requireId()], $this->shownStoryIds());
    }

    public function testWiderCoverageOutranksMoreShares(): void
    {
        $shared = $this->storyOf([
            [$this->articleFeed('shared-one'), 'one.example'],
            [$this->articleFeed('shared-two'), 'two.example'],
            [$this->socialFeed('ann'), 'one.example'],
            [$this->socialFeed('ben'), 'two.example'],
            [$this->socialFeed('cat'), 'one.example'],
        ]);
        $wide = $this->storyOf([
            [$this->articleFeed('wide-one'), 'one.example'],
            [$this->articleFeed('wide-two'), 'two.example'],
            [$this->articleFeed('wide-three'), 'three.example'],
        ], '2031-05-14 08:00:00');

        self::assertSame([$wide->requireId(), $shared->requireId()], $this->shownStoryIds());
    }

    public function testThreeSourcesFirstSeenSinceTheCutoffMakeAStoryRising(): void
    {
        $this->storyOf([
            [$this->articleFeed('alpha'), 'alpha.example', self::SINCE_THE_RISE],
            [$this->articleFeed('beta'), 'beta.example', self::SINCE_THE_RISE],
            [$this->articleFeed('gamma'), 'gamma.example', self::SINCE_THE_RISE],
        ]);

        self::assertTrue($this->ranked()[0]->isRising());
        self::assertEquals(
            new NewSourcesModel(3, new \DateTimeImmutable(self::RISING_SINCE)),
            $this->ranked()[0]->newSources,
        );
    }

    public function testAMemberAtTheCutoffIsNew(): void
    {
        $this->storyOf([
            [$this->articleFeed('alpha'), 'alpha.example', self::RISING_SINCE],
            [$this->articleFeed('beta'), 'beta.example', self::SINCE_THE_RISE],
            [$this->articleFeed('gamma'), 'gamma.example', self::SINCE_THE_RISE],
        ]);

        self::assertTrue($this->ranked()[0]->isRising());
    }

    public function testOldSourcesPostingAgainDoNotMakeAStoryRising(): void
    {
        $alpha = $this->articleFeed('alpha');
        $beta = $this->articleFeed('beta');
        $this->storyOf([
            [$alpha, 'alpha.example', self::BEFORE_THE_RISE],
            [$alpha, 'alpha.example', self::SINCE_THE_RISE],
            [$beta, 'beta.example', self::BEFORE_THE_RISE],
            [$beta, 'beta.example', self::SINCE_THE_RISE],
            [$this->articleFeed('gamma'), 'gamma.example', self::SINCE_THE_RISE],
        ]);

        self::assertFalse($this->ranked()[0]->isRising());
    }

    public function testAnOldStoryWhoseSourcesPostAgainHasNoNewSource(): void
    {
        $alpha = $this->articleFeed('alpha');
        $beta = $this->articleFeed('beta');
        $this->storyOf([
            [$alpha, 'alpha.example', self::BEFORE_THE_RISE],
            [$alpha, 'alpha.example', self::SINCE_THE_RISE],
            [$beta, 'beta.example', self::BEFORE_THE_RISE],
            [$beta, 'beta.example', self::SINCE_THE_RISE],
        ]);

        self::assertSame(0, $this->ranked()[0]->newSources->count);
    }

    public function testTimelineCopiesOfOnePostAreOneNewSource(): void
    {
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 11:00:00', [
            [$this->member($this->articleFeed('alpha'), self::SINCE_THE_RISE), 'alpha.example'],
            ...$this->copiesAt(self::SINCE_THE_RISE, self::POST, 'shared.example', 'home', 'discover', 'local'),
        ]);

        self::assertFalse($this->ranked()[0]->isRising());
    }

    public function testASharingAccountFirstSeenSinceTheCutoffIsANewSource(): void
    {
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 11:00:00', [
            ...$this->twoArticleSitesSinceTheRise(),
            ...$this->copiesAt(self::SINCE_THE_RISE, self::POST, 'shared.example', 'home'),
        ]);

        self::assertTrue($this->ranked()[0]->isRising());
    }

    public function testAnAccountPostingAgainSinceTheCutoffIsNoNewSource(): void
    {
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 11:00:00', [
            ...$this->twoArticleSitesSinceTheRise(),
            ...$this->copiesAt(self::BEFORE_THE_RISE, self::POST, 'shared.example', 'home'),
            ...$this->copiesAt(self::SINCE_THE_RISE, self::SAME_POSTERS_OTHER_POST, 'shared.example', 'discover'),
        ]);

        self::assertSame(2, $this->ranked()[0]->newSources->count);
        self::assertFalse($this->ranked()[0]->isRising());
    }

    public function testAFeedWhosePostsNameNoAuthorFirstSeenSinceTheCutoffIsANewSource(): void
    {
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 11:00:00', [
            ...$this->twoArticleSitesSinceTheRise(),
            [$this->member($this->socialFeed('home'), self::SINCE_THE_RISE), 'shared.example'],
        ]);

        self::assertTrue($this->ranked()[0]->isRising());
    }

    public function testAFeedWhosePostsNameNoAuthorPostingAgainIsNoNewSource(): void
    {
        $home = $this->socialFeed('home');
        $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 11:00:00', [
            ...$this->twoArticleSitesSinceTheRise(),
            [$this->member($home, self::BEFORE_THE_RISE), 'shared.example'],
            [$this->member($home, self::SINCE_THE_RISE), 'shared.example'],
        ]);

        self::assertFalse($this->ranked()[0]->isRising());
    }

    public function testARisingStoryRanksAboveAWiderOne(): void
    {
        $wide = $this->storyOf([
            [$this->articleFeed('wide-one'), 'one.example', self::BEFORE_THE_RISE],
            [$this->articleFeed('wide-two'), 'two.example', self::BEFORE_THE_RISE],
            [$this->articleFeed('wide-three'), 'three.example', self::BEFORE_THE_RISE],
            [$this->articleFeed('wide-four'), 'four.example', self::BEFORE_THE_RISE],
            [$this->articleFeed('wide-five'), 'five.example', self::BEFORE_THE_RISE],
        ], '2031-05-14 11:00:00');
        $rising = $this->storyOf([
            [$this->articleFeed('rising-one'), 'one.example', self::SINCE_THE_RISE],
            [$this->articleFeed('rising-two'), 'two.example', self::SINCE_THE_RISE],
            [$this->articleFeed('rising-three'), 'three.example', self::SINCE_THE_RISE],
        ]);

        self::assertSame([$rising->requireId(), $wide->requireId()], $this->shownStoryIds());
    }

    public function testPostsSharingTwoSitesCarryAStoryWithoutAnArticleFeed(): void
    {
        $story = $this->storyOf([
            [$this->socialFeed('ann'), 'outlet.example'],
            [$this->socialFeed('ben'), 'other.example'],
        ]);

        self::assertSame([$story->requireId()], $this->shownStoryIds());
    }

    public function testPostsWhoseCardsNameNoStoryAddNoSource(): void
    {
        $this->storyOf([
            [$this->articleFeed('outlet'), 'outlet.example'],
            [$this->socialFeed('ann'), null],
            [$this->socialFeed('ben'), null],
        ]);

        self::assertSame([], $this->shownStoryIds());
    }

    public function testTheShownEntriesAreArticlesAndPostsSharingAStoryCard(): void
    {
        $article = $this->member($this->articleFeed('outlet'));
        $carded = $this->member($this->socialFeed('ann'));
        $uncarded = $this->member($this->socialFeed('ben'));
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$article, 'outlet.example'],
            [$carded, 'other.example'],
            [$uncarded, null],
        ]);

        self::assertSame(
            [$story->requireId() => [$article->requireId(), $carded->requireId()]],
            $this->stories()
                ->shownEntriesByStory(TrendingWindow::Day, [$story->requireId()])
                ->entryIdsByStory(),
        );
        self::assertSame(
            [],
            $this->stories()
                ->shownEntriesByStory(TrendingWindow::Day, [])
                ->entryIdsByStory(),
        );
    }

    public function testShownEntriesCarryTheirLinksHash(): void
    {
        $article = $this->member($this->articleFeed('outlet'));
        $carded = $this->member($this->socialFeed('ann'));
        $this->entityManager->persist(new LinkCard($carded, 0, SharedLinks::of(
            $this->entityManager,
            new LinkCardContent('https://outlet.example/storm', 'Storm', null, null, 'Outlet'),
        )));
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$article, 'outlet.example'],
            [$carded, 'outlet.example'],
        ]);

        $shown = $this->stories()
            ->shownEntriesByStory(TrendingWindow::Day, [$story->requireId()]);

        self::assertNull($shown->resolveLinkHash($article->requireId(), $article->requireId()));
        self::assertSame(
            (new UrlNormalizer())->hash('https://outlet.example/storm'),
            $shown->resolveLinkHash($carded->requireId(), $carded->requireId()),
        );
    }

    public function testAShownPostIsKeyedByItsResolvedHash(): void
    {
        $carded = $this->member($this->socialFeed('ann'));
        $short = SharedLinks::of(
            $this->entityManager,
            new LinkCardContent('https://n.pr/x', 'Storm', null, null, 'n.pr'),
        );
        $this->entityManager->persist(new LinkCard($carded, 0, $short));
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE shared_link_resolution SET status = 'resolved', resolved_url = ?, resolved_url_hash = ?"
            . ' WHERE shared_link_id = ?',
            ['https://www.npr.org/storm', 'resolved-hash', $short->requireId()],
        );
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$carded, 'npr.org'],
        ]);

        $shown = $this->stories()
            ->shownEntriesByStory(TrendingWindow::Day, [$story->requireId()]);

        self::assertSame('resolved-hash', $shown->resolveLinkHash($carded->requireId(), $carded->requireId()));
    }

    public function testThreeTimelineCopiesOfOnePostCountAsOneSource(): void
    {
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('alpha')), 'alpha.example'],
            [$this->member($this->articleFeed('beta')), 'beta.example'],
            ...$this->copiesOf(self::POST, 'shared.example', 'home', 'discover', 'local'),
        ]);

        self::assertSame([[$story->requireId(), 3]], $this->shownStoriesAndSources());
    }

    public function testTwoAccountsSharingTheStoryAreTwoSources(): void
    {
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('alpha')), 'alpha.example'],
            [$this->member($this->articleFeed('beta')), 'beta.example'],
            ...$this->copiesOf(self::POST, 'shared.example', 'home'),
            ...$this->copiesOf(self::OTHER_POST, 'other.example', 'discover'),
        ]);

        self::assertSame([[$story->requireId(), 4]], $this->shownStoriesAndSources());
    }

    public function testCopiesOfOnePostDoNotLiftAStoryOverTheMinimum(): void
    {
        $this->fiveStoriesOfThreeArticleFeeds();
        $copied = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 11:00:00', [
            ...$this->copiesOf(self::POST, 'outlet.example', 'home', 'discover'),
            ...$this->copiesOf(self::OTHER_POST, 'other.example', 'local'),
        ]);

        self::assertNotContains($copied->requireId(), $this->shownStoryIds());
    }

    public function testPostsWithoutAStoryCardAreNoSources(): void
    {
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('alpha')), 'alpha.example'],
            [$this->member($this->articleFeed('beta')), 'beta.example'],
            [$this->member($this->socialFeed('home')), null],
            [$this->member($this->socialFeed('discover')), null],
        ]);

        self::assertSame([[$story->requireId(), 2]], $this->shownStoriesAndSources());
    }

    public function testEveryAccountSharingAStoryCardIsASourceWhateverSiteItShares(): void
    {
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('alpha')), 'alpha.example'],
            [$this->member($this->articleFeed('beta')), 'beta.example'],
            [$this->member($this->socialFeed('ann')), 'alpha.example'],
            [$this->member($this->socialFeed('ben')), 'other.example'],
            [$this->member($this->socialFeed('cat')), 'other.example'],
        ]);

        self::assertSame([[$story->requireId(), 5]], $this->shownStoriesAndSources());
    }

    public function testTwoPostsOfOneAccountAreOneSource(): void
    {
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('alpha')), 'alpha.example'],
            [$this->member($this->articleFeed('beta')), 'beta.example'],
            ...$this->copiesOf(self::POST, 'shared.example', 'home'),
            ...$this->copiesOf(self::SAME_POSTERS_OTHER_POST, 'other.example', 'discover'),
        ]);

        self::assertSame([[$story->requireId(), 3]], $this->shownStoriesAndSources());
    }

    public function testAStoryPlacedInBothWindowsRanksInEachWithOnlyThatWindowsMembers(): void
    {
        $inBoth = [$this->member($this->articleFeed('alpha')), $this->member($this->articleFeed('beta'))];
        $members = [...$inBoth, $this->member($this->articleFeed('gamma'))];
        $story = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', ...$members);
        $this->fixtures->place(TrendingWindow::Day, $story, ...$inBoth);

        self::assertSame([[$story->requireId(), 2]], $this->rankedIn(TrendingWindow::Day, null));
        self::assertSame([[$story->requireId(), 3]], $this->rankedIn(TrendingWindow::Week, null));
    }

    public function testAMemberPlacedInNeitherWindowCountsInNeither(): void
    {
        $story = $this->fixtures->story(
            TrendingWindow::Week,
            '2031-05-14 10:00:00',
            $this->member($this->articleFeed('alpha')),
            $this->member($this->articleFeed('beta')),
        );
        $this->fixtures->join($story, '2031-05-14 11:00:00', $this->member($this->articleFeed('gamma')));

        self::assertSame([], $this->rankedIn(TrendingWindow::Day, null));
        self::assertSame([[$story->requireId(), 2]], $this->rankedIn(TrendingWindow::Week, null));
    }

    public function testAnEarlierCopyInAnotherStoryLeavesThisStorysCopyCounted(): void
    {
        $url = 'https://news.example.com/storm';
        $this->fixtures->story(
            TrendingWindow::Week,
            '2031-05-14 08:00:00',
            $this->fixtures->article($this->articleFeed('alpha'), 'Storm', '2031-05-14 08:00:00', $url),
        );
        $story = $this->fixtures->story(
            TrendingWindow::Week,
            '2031-05-14 10:00:00',
            $this->fixtures->article($this->articleFeed('beta'), 'Storm', '2031-05-14 09:00:00', $url),
            $this->member($this->articleFeed('gamma')),
        );

        self::assertSame([[$story->requireId(), 2]], $this->rankedIn(TrendingWindow::Week, null));
    }

    public function testAnEarlierCopyPlacedOnlyInTheWeekLeavesTheDaysCopyCounted(): void
    {
        $url = 'https://news.example.com/storm';
        $weekOnly = $this->fixtures->article($this->articleFeed('alpha'), 'Storm', '2031-05-14 08:00:00', $url);
        $inBoth = [
            $this->fixtures->article($this->articleFeed('beta'), 'Storm', '2031-05-14 09:00:00', $url),
            $this->member($this->articleFeed('gamma')),
        ];
        $story = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', $weekOnly, ...$inBoth);
        $this->fixtures->place(TrendingWindow::Day, $story, ...$inBoth);

        self::assertSame([[$story->requireId(), 2]], $this->rankedIn(TrendingWindow::Day, null));
    }

    public function testCopiesOfOneItemInTwoArticleFeedsAreOneSource(): void
    {
        $first = $this->fixtures->article($this->articleFeed('alpha'), 'Post', '2031-05-14 08:00:00', self::POST);
        $item = LemmyPostEntries::linkItem($first);
        $this->entityManager->persist($item);
        $second = $this->fixtures->article($this->articleFeed('beta'), 'Post', '2031-05-14 09:00:00', self::OTHER_POST);
        $second->linkTo($item);
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $first,
            $second,
            $this->member($this->articleFeed('gamma')),
        );

        self::assertSame([[$story->requireId(), 2]], $this->rankedIn(TrendingWindow::Day, null));
    }

    public function testTimelineCopiesOfOneItemWithAndWithoutAnAuthorAreOneSource(): void
    {
        [[$withAuthor, $site], [$withoutAuthor]] = $this->copiesOf(self::POST, 'shared.example', 'home', 'discover');
        $withoutAuthor->setAuthor(new EntryAuthor());
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, self::POST);
        $this->entityManager->persist($item);
        $withAuthor->linkTo($item);
        $withoutAuthor->linkTo($item);
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('alpha')), 'alpha.example'],
            [$this->member($this->articleFeed('beta')), 'beta.example'],
            [$withAuthor, $site],
            [$withoutAuthor, $site],
        ]);

        self::assertSame([[$story->requireId(), 3]], $this->shownStoriesAndSources());
    }

    public function testALemmyRssCopyAndItsNetworkCopyAreOneSource(): void
    {
        $networkFeed = $this->fixtures->feed('lemmy-all', SocialNetwork::Lemmy);
        $this->fixtures->subscribe($this->reader, $networkFeed);
        [$rssCopy, $networkCopy] = LemmyPostEntries::persistCopies(
            $this->entityManager,
            $this->articleFeed('lemmy-rss'),
            $networkFeed,
        );
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('alpha')), 'alpha.example'],
            [$this->member($this->articleFeed('beta')), 'beta.example'],
            [$rssCopy, 'shared.example'],
            [$networkCopy, 'shared.example'],
        ]);

        self::assertSame([[$story->requireId(), 3]], $this->shownStoriesAndSources());
    }

    public function testACrossPostGroupIsOneSource(): void
    {
        $alone = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('alpha')), 'alpha.example'],
            [$this->member($this->articleFeed('beta')), 'beta.example'],
            ...$this->persistCrossPostsIn('h1', 'solo'),
        ]);
        $grouped = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$this->member($this->articleFeed('gamma')), 'gamma.example'],
            [$this->member($this->articleFeed('delta')), 'delta.example'],
            ...$this->persistCrossPostsIn('h2', 'games', 'retrogaming', 'technology'),
        ]);

        self::assertSame(
            [[$grouped->requireId(), 3], [$alone->requireId(), 3]],
            $this->shownStoriesAndSources(),
        );
    }

    public function testAnEarlierCopyFromASocialFeedLeavesAnArticleFeedsCopyCounted(): void
    {
        $url = 'https://news.example.com/storm';
        $post = $this->fixtures->article($this->socialFeed('ann'), 'Storm', '2031-05-14 08:00:00', $url);
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$post, 'news.example.com'],
            [$this->fixtures->article($this->articleFeed('alpha'), 'Storm', '2031-05-14 09:00:00', $url), null],
            [$this->member($this->articleFeed('beta')), null],
        ]);

        self::assertSame([[$story->requireId(), 3]], $this->rankedIn(TrendingWindow::Day, null));
    }

    public function testTheWeekLeavesOutAStoryIdShownInTheDay(): void
    {
        $story = $this->twoFeedWeekStory();
        $other = $this->twoFeedWeekStory();

        self::assertSame([[$other->requireId(), 2]], $this->rankedIn(
            TrendingWindow::Week,
            new ShorterWindowStoriesModel([$story->requireId()], new \DateTimeImmutable('2031-05-13 12:00:00')),
        ));
    }

    public function testAnEmptyDayLeavesNothingOutOfTheWeek(): void
    {
        $story = $this->twoFeedWeekStory();

        self::assertSame([[$story->requireId(), 2]], $this->rankedIn(TrendingWindow::Week, null));
    }

    public function testAHiddenStoryIsLeftOutAndAnotherUsersHideRowIsIgnored(): void
    {
        $story = $this->twoFeedWeekStory();
        $kept = $this->twoFeedWeekStory();

        $this->fixtures->hide($this->reader, $story);
        $this->fixtures->hide($this->fixtures->reader('sites-other@example.com'), $kept);

        self::assertSame([[$kept->requireId(), 2]], $this->rankedIn(TrendingWindow::Week, null));
    }

    public function testShownEntriesAndViewedReadOnlyTheWindowsMembers(): void
    {
        $inBoth = $this->member($this->articleFeed('alpha'));
        $weekOnly = $this->member($this->articleFeed('beta'));
        $story = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', $inBoth, $weekOnly);
        $this->fixtures->place(TrendingWindow::Day, $story, $inBoth);
        $state = new EntryState($this->reader, $weekOnly);
        $state->markViewed(new \DateTimeImmutable('2031-05-14 11:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
        $userId = $this->reader->requireId();
        $storyIds = [$story->requireId()];

        self::assertSame(
            [$story->requireId() => [$inBoth->requireId()]],
            $this->stories()->shownEntriesByStory(TrendingWindow::Day, $storyIds)->entryIdsByStory(),
        );
        self::assertSame(
            [$story->requireId() => [$inBoth->requireId(), $weekOnly->requireId()]],
            $this->stories()->shownEntriesByStory(TrendingWindow::Week, $storyIds)->entryIdsByStory(),
        );
        self::assertSame([], $this->stories()->viewedStoryIds($userId, TrendingWindow::Day, $storyIds));
        self::assertSame($storyIds, $this->stories()->viewedStoryIds($userId, TrendingWindow::Week, $storyIds));
        self::assertSame([], $this->stories()->viewedStoryIds($userId, TrendingWindow::Week, []));
    }

    public function testRankedForUserIsOnlyTheirStories(): void
    {
        $other = $this->fixtures->reader('sites-other-owner@example.com');
        $members = [$this->member($this->articleFeed('alpha')), $this->member($this->articleFeed('beta'))];
        $this->fixtures->subscribe($other, ...$this->entityManager->getRepository(Feed::class)->findAll());
        $own = $this->fixtures->storyOf($this->reader, TrendingWindow::Day, '2031-05-14 10:00:00', ...$members);
        $this->fixtures->storyOf($other, TrendingWindow::Day, '2031-05-14 11:00:00', ...$members);

        self::assertSame([[$own->requireId(), 2]], $this->rankedIn(TrendingWindow::Day, null));
    }

    public function testAMemberFromASwitchedOffFeedStillCounts(): void
    {
        $switchedOff = $this->articleFeed('gamma');
        $story = $this->fixtures->storyOf(
            $this->reader,
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->member($this->articleFeed('alpha')),
            $this->member($this->articleFeed('beta')),
            $this->member($switchedOff),
        );
        $subscription = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $this->reader, 'feed' => $switchedOff]);
        self::assertInstanceOf(Subscription::class, $subscription);

        $subscription->changeInclusions(new InclusionChange(trending: false));
        $this->entityManager->flush();

        self::assertSame([[$story->requireId(), 3]], $this->rankedIn(TrendingWindow::Day, null));
    }

    public function testRequireOwnedByRefusesAStoryThatIsGone(): void
    {
        $story = $this->twoFeedWeekStory();
        $this->stories()->requireOwnedBy($this->reader->requireId(), $story->requireId());

        $this->expectException(TrendingStoryNotFoundException::class);

        $this->stories()->requireOwnedBy($this->reader->requireId(), $story->requireId() + 1);
    }

    public function testRequireOwnedByRefusesAnotherUsersStory(): void
    {
        $story = $this->twoFeedWeekStory();
        $other = $this->fixtures->reader('sites-not-the-owner@example.com');

        $this->expectException(TrendingStoryNotFoundException::class);

        $this->stories()->requireOwnedBy($other->requireId(), $story->requireId());
    }

    private function twoFeedWeekStory(): TrendingStory
    {
        ++$this->weekStories;

        return $this->fixtures->story(
            TrendingWindow::Week,
            \sprintf('2031-05-14 %02d:00:00', 11 - $this->weekStories),
            $this->member($this->articleFeed('first-' . $this->weekStories)),
            $this->member($this->articleFeed('second-' . $this->weekStories)),
        );
    }

    /**
     * @return list<array{int, int}> each ranked story with its source count
     */
    private function rankedIn(
        TrendingWindow $window,
        ?ShorterWindowStoriesModel $shorterWindow,
        ?User $reader = null,
    ): array {
        $ranked = $this->stories()->rankedForUser(
            new ReaderWindowModel(
                ($reader ?? $this->reader)->requireId(),
                $window,
                TrendingWindow::MULTIPLE_SOURCES,
                $shorterWindow,
                new \DateTimeImmutable(self::RISING_SINCE),
            ),
            TrendingStories::MAX_STORIES,
        );

        return array_map(
            static fn (RankedStoryModel $story): array => [$story->storyId, $story->outletCount],
            $ranked,
        );
    }

    public function testRankedStoriesCarryTheirFirstAndLastJoin(): void
    {
        $story = $this->storyOf([
            [$this->articleFeed('outlet'), 'outlet.example'],
            [$this->articleFeed('second'), 'second.example'],
        ]);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE trending_story SET first_joined_at = ?, last_joined_at = ? WHERE id = ?',
            ['2031-05-14 08:00:00', '2031-05-14 11:00:00', $story->requireId()],
        );

        $lifespan = $this->ranked()[0]->lifespan;

        self::assertEquals(new \DateTimeImmutable('2031-05-14 08:00:00'), $lifespan->createdAt);
        self::assertEquals(new \DateTimeImmutable('2031-05-14 11:00:00'), $lifespan->lastAddedAt);
    }

    public function testTitlesPreferTheLlmTitle(): void
    {
        $first = $this->storyOf([
            [$this->articleFeed('outlet'), 'outlet.example'],
            [$this->articleFeed('second'), 'second.example'],
        ]);
        $second = $this->storyOf([
            [$this->articleFeed('third'), 'third.example'],
            [$this->articleFeed('fourth'), 'fourth.example'],
        ]);
        $this->fixtures->storeTitles($first, 'Hafenstreik in Hamburg', 'Hafenarbeiter in Hamburg streiken');
        $this->fixtures->storeTitles($second, 'Hafenstreik in Hamburg', null);

        $headings = $this->entityManager->getRepository(TrendingStory::class)
            ->findHeadings([$first->requireId(), $second->requireId()]);

        self::assertEquals(
            [
                $first->requireId() => new StoryHeadingModel('Hafenarbeiter in Hamburg streiken', null),
                $second->requireId() => new StoryHeadingModel('Hafenstreik in Hamburg', null),
            ],
            $headings,
        );
    }

    public function testHeadingsCarryTheLlmSynopsis(): void
    {
        $story = $this->storyOf([
            [$this->articleFeed('outlet'), 'outlet.example'],
            [$this->articleFeed('second'), 'second.example'],
        ]);
        $this->fixtures->storeTitles(
            $story,
            'Hafenstreik in Hamburg',
            'Hafenarbeiter in Hamburg streiken',
            'Die Arbeit ruht.',
        );

        self::assertEquals(
            [$story->requireId() => new StoryHeadingModel('Hafenarbeiter in Hamburg streiken', 'Die Arbeit ruht.')],
            $this->entityManager->getRepository(TrendingStory::class)->findHeadings([$story->requireId()]),
        );
    }

    public function testHeadingsLeaveOutAStoryWithoutTitles(): void
    {
        $untitled = $this->storyOf([
            [$this->articleFeed('outlet'), 'outlet.example'],
            [$this->articleFeed('second'), 'second.example'],
        ]);

        self::assertSame([], $this->entityManager->getRepository(TrendingStory::class)
            ->findHeadings([$untitled->requireId()]));
    }

    public function testHeadingsOfNoStoriesRunNoQuery(): void
    {
        self::assertSame([], $this->entityManager->getRepository(TrendingStory::class)->findHeadings([]));
    }

    public function testMemberHeadlinesTakeOnePerOutletNewestFirst(): void
    {
        $members = [];
        $outlets = [];
        for ($outlet = 0; $outlet < 14; ++$outlet) {
            $outlets[$outlet] = $this->articleFeed('outlet-' . $outlet);
            $members[] = [$this->fixtures->entry(
                $outlets[$outlet],
                'Headline ' . $outlet,
                \sprintf('2031-05-14 %02d:00:00', $outlet),
            ), null];
        }
        $newer = $this->fixtures->entry($outlets[0], 'Spiegel: Newer headline', '2031-05-14 14:00:00');
        $members[] = [$newer, null];
        $members[] = [$this->fixtures->entry($this->socialFeed('ann'), 'A post', '2031-05-14 15:00:00'), null];
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 16:00:00', $members);
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            "UPDATE feed SET title = 'DER SPIEGEL', language = 'de' WHERE id = ?",
            [$outlets[0]->requireId()],
        );
        $connection->executeStatement(
            "UPDATE entry SET summary = '<p>Der Hafen steht still.</p>' WHERE id = ?",
            [$newer->requireId()],
        );

        $headlines = $this->stories()->findMemberHeadlines($story->requireId(), 12);

        self::assertSame(
            ['Spiegel: Newer headline', ...array_map(
                static fn (int $outlet): string => 'Headline ' . $outlet,
                range(13, 3),
            )],
            array_map(static fn (StoryHeadlineModel $headline): string => $headline->headline, $headlines),
        );
        self::assertEquals(
            new StoryHeadlineModel(
                'Spiegel: Newer headline',
                'Der Hafen steht still.',
                'DER SPIEGEL',
                FeedLanguage::German,
            ),
            $headlines[0],
        );
        self::assertSame('', $headlines[1]->snippet);
    }

    public function testADerivedHeadlinesSnippetStartsAfterIt(): void
    {
        $derived = $this->member($this->articleFeed('outlet'));
        $derived->setHeadline(Headline::derived('Der Hafen steht still'));
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [[$derived, null]]);
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE entry SET summary = 'Der Hafen steht still. Seit Montag.' WHERE id = ?",
            [$derived->requireId()],
        );

        $headlines = $this->stories()->findMemberHeadlines($story->requireId(), 12);

        self::assertSame('Der Hafen steht still', $headlines[0]->headline);
        self::assertSame('. Seit Montag.', $headlines[0]->snippet);
    }

    public function testMemberHeadlinesOfAPostStoryReadItsCards(): void
    {
        $older = $this->fixtures->linkShare($this->socialFeed('ann'), '2031-05-14 08:00:00', new LinkCardContent(
            'https://outlet.example/strike',
            'Port strike halts traffic',
            '<p>The port is idle.</p>',
            null,
            'Outlet',
        ));
        $newer = $this->fixtures->linkShare($this->socialFeed('ben'), '2031-05-14 09:00:00', new LinkCardContent(
            'https://other.example/strike',
            'Dockers walk out',
            null,
            null,
            'Other',
        ));
        $alsoOlder = $this->fixtures->linkShare($this->socialFeed('cat'), '2031-05-14 07:00:00', new LinkCardContent(
            'https://outlet.example/strike',
            'Port strike halts traffic',
            '<p>The port is idle.</p>',
            null,
            'Outlet',
        ));
        $uncarded = $this->fixtures->linkShare($this->socialFeed('dan'), '2031-05-14 10:00:00', new LinkCardContent(
            'https://elsewhere.example/strike',
            'Not a story card',
            null,
            null,
            'Elsewhere',
        ));
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 11:00:00', [
            [$older, 'outlet.example'],
            [$newer, 'other.example'],
            [$alsoOlder, 'outlet.example'],
            [$uncarded, null],
        ]);

        self::assertEquals(
            [
                new StoryHeadlineModel('Dockers walk out', ''),
                new StoryHeadlineModel('Port strike halts traffic', 'The port is idle.'),
            ],
            $this->stories()->findMemberHeadlines($story->requireId(), 12),
        );
        self::assertCount(1, $this->stories()->findMemberHeadlines($story->requireId(), 1));
    }

    public function testAStoryTitledBeforeSynopsesIsDueAgain(): void
    {
        $story = $this->storyOf([
            [$this->articleFeed('outlet'), 'outlet.example'],
            [$this->articleFeed('second'), 'second.example'],
        ]);
        $this->recordTitle($story, 'Hafenstreik', 0, '2031-05-14 05:00:00');

        $due = $this->findDueAtNoon();

        self::assertSame([$story->requireId()], $due);
    }

    public function testATitlesMemberCountCountsCopiesOfOneItemOnce(): void
    {
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', ...$this->persistLemmyCopies());
        $this->stories()->recordHeading(
            $story->requireId(),
            new StoryHeadingModel('Hafenstreik', null),
            new \DateTimeImmutable('2031-05-14 08:00:00'),
        );

        $storedCount = $this->entityManager->getConnection()->fetchOne(
            'SELECT llm_title_member_count FROM trending_story WHERE id = ?',
            [$story->requireId()],
        );

        self::assertIsNumeric($storedCount);
        self::assertSame(1, (int) $storedCount);
    }

    public function testATitlesMemberCountCountsACrossPostGroupOnce(): void
    {
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            ...[
                ...array_column($this->persistCrossPostsIn('h1', 'games', 'retrogaming', 'technology'), 0),
                $this->member($this->articleFeed('alpha')),
                $this->member($this->articleFeed('beta')),
            ],
        );
        $this->stories()->recordHeading(
            $story->requireId(),
            new StoryHeadingModel('Before Rainbow Six', null),
            new \DateTimeImmutable('2031-05-14 08:00:00'),
        );

        $storedCount = $this->entityManager->getConnection()->fetchOne(
            'SELECT llm_title_member_count FROM trending_story WHERE id = ?',
            [$story->requireId()],
        );

        self::assertIsNumeric($storedCount);
        self::assertSame(3, (int) $storedCount);
    }

    public function testStoriesDueForATitleComeInIdOrderWhateverTheirLastSeenOrder(): void
    {
        $first = $this->storyOf([[$this->articleFeed('first'), 'first.example']]);
        $second = $this->storyOf([[$this->articleFeed('second'), 'second.example']]);
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            'UPDATE trending_story SET last_seen = ? WHERE id = ?',
            ['2031-05-14 12:00:00', $first->requireId()],
        );
        $connection->executeStatement(
            'UPDATE trending_story SET last_seen = ? WHERE id = ?',
            ['2031-05-14 09:00:00', $second->requireId()],
        );

        $due = $this->findDueAtNoon();

        self::assertSame([$first->requireId(), $second->requireId()], $due);
    }

    public function testCopiesOfOneItemDoNotGrowATitledStoryIntoATitleDue(): void
    {
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            ...[
                ...$this->persistLemmyCopies(),
                $this->member($this->articleFeed('outlet')),
                $this->member($this->articleFeed('second')),
            ],
        );
        $this->recordTitle($story, 'Hafenstreik', 2, '2031-05-14 05:00:00');

        $due = $this->findDueAtNoon();

        self::assertSame([], $due);
    }

    public function testATitledStoryGrownByHalfIsNotDue(): void
    {
        $story = $this->storyOf([
            [$this->articleFeed('first'), 'first.example'],
            [$this->articleFeed('second'), 'second.example'],
            [$this->articleFeed('third'), 'third.example'],
        ]);
        $this->recordTitle($story, 'Hafenstreik', 2, '2031-05-14 04:00:00');

        self::assertSame([], $this->findDueAtNoon());
    }

    public function testATitledStoryDoublesButWaitsSixHours(): void
    {
        $story = $this->storyOf([
            [$this->articleFeed('first'), 'first.example'],
            [$this->articleFeed('second'), 'second.example'],
        ]);
        $this->recordTitle($story, 'Hafenstreik', 1, '2031-05-14 08:00:00');

        self::assertSame([], $this->findDueAtNoon());
    }

    public function testADoubledStoryIsDueSixHoursAfterItsTitle(): void
    {
        $story = $this->storyOf([
            [$this->articleFeed('first'), 'first.example'],
            [$this->articleFeed('second'), 'second.example'],
        ]);
        $this->recordTitle($story, 'Hafenstreik', 1, '2031-05-14 05:00:00');

        self::assertSame([$story->requireId()], $this->findDueAtNoon());
    }

    public function testATitledStoryAbsorbingAnotherIsDueSixHoursAfterItsTitle(): void
    {
        $survivor = $this->titledStoryAbsorbingAnother('2031-05-14 05:00:00');

        self::assertSame([$survivor->requireId()], $this->findDueAtNoon());
    }

    public function testATitledStoryAbsorbingAnotherWaitsSixHours(): void
    {
        $this->titledStoryAbsorbingAnother('2031-05-14 07:00:00');

        self::assertSame([], $this->findDueAtNoon());
    }

    public function testAnUntitledStoryIsRetriedAfterAnHour(): void
    {
        $story = $this->storyOf([[$this->articleFeed('first'), 'first.example']]);
        $this->recordTitle($story, null, null, '2031-05-14 10:30:00');

        self::assertSame([$story->requireId()], $this->findDueAtNoon());
    }

    public function testAStoryNeverTriedIsDueSinceItFirstAppeared(): void
    {
        $story = $this->storyOf([[$this->articleFeed('first'), 'first.example']]);
        $this->markFirstSeen($story, '2031-05-14 09:00:00');

        self::assertSame([$story->requireId() => '2031-05-14 09:00:00'], $this->findDueSinceAtNoon());
    }

    public function testAnUntitledStoryIsDueAnHourAfterItsLastTryAndATitledOneSixHoursAfterItsTitle(): void
    {
        $untitled = $this->storyOf([[$this->articleFeed('first'), 'first.example']]);
        $this->recordTitle($untitled, null, null, '2031-05-14 09:00:00');
        $titled = $this->storyOf([
            [$this->articleFeed('second'), 'second.example'],
            [$this->articleFeed('third'), 'third.example'],
        ]);
        $this->recordTitle($titled, 'Hafenstreik', 1, '2031-05-14 04:30:00');

        self::assertSame(
            [$untitled->requireId() => '2031-05-14 10:00:00', $titled->requireId() => '2031-05-14 10:30:00'],
            $this->findDueSinceAtNoon(),
        );
    }

    /** @return array<int, string> */
    private function findDueSinceAtNoon(): array
    {
        return array_map(
            static fn (\DateTimeImmutable $dueSince): string => $dueSince->format('Y-m-d H:i:s'),
            $this->findDue(),
        );
    }

    private function markFirstSeen(TrendingStory $story, string $firstSeen): void
    {
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE trending_story SET first_seen = ? WHERE id = ?',
            [$firstSeen, $story->requireId()],
        );
    }

    private function recordTitle(TrendingStory $story, ?string $title, ?int $memberCount, string $attemptedAt): void
    {
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE trending_story SET llm_title = ?, llm_title_member_count = ?, llm_title_attempted_at = ?'
            . ' WHERE id = ?',
            [$title, $memberCount, $attemptedAt, $story->requireId()],
        );
    }

    /** A titled story of three sources absorbs one of a single source: far from doubled, yet a new event. */
    private function titledStoryAbsorbingAnother(string $titledAt): TrendingStory
    {
        $survivor = $this->storyOf([
            [$this->articleFeed('first'), 'first.example'],
            [$this->articleFeed('second'), 'second.example'],
            [$this->articleFeed('third'), 'third.example'],
        ]);
        $this->recordTitle($survivor, 'Hafenstreik', 3, $titledAt);
        $merged = $this->storyOf([[$this->articleFeed('fourth'), 'fourth.example']]);

        TrendingWiring::history($this->entityManager)
            ->merge(new StoryMergeModel($survivor->requireId(), $merged->requireId()));

        return $survivor;
    }

    /** @return list<int> */
    private function findDueAtNoon(): array
    {
        return array_keys($this->findDue());
    }

    /** @return array<int, \DateTimeImmutable> */
    private function findDue(): array
    {
        return $this->stories()->findStoriesDueForTitle(
            $this->reader->requireId(),
            new StoryTitleCutoffsModel(
                new \DateTimeImmutable('2031-05-14 12:00:00'),
                new \DateInterval('PT1H'),
                new \DateInterval('PT6H'),
            ),
            new \DateTimeImmutable('2031-05-07 00:00:00'),
        );
    }

    /** @param list<array{0: Feed, 1: ?string, 2?: string}> $feedsAndSites each feed, its site and its member's date */
    private function storyOf(array $feedsAndSites, string $lastSeen = '2031-05-14 10:00:00'): TrendingStory
    {
        return $this->fixtures->storyOfSites(TrendingWindow::Day, $lastSeen, array_map(
            fn (array $feedAndSite): array => [
                $this->member($feedAndSite[0], $feedAndSite[2] ?? self::MEMBER_DATE),
                $feedAndSite[1],
            ],
            $feedsAndSites,
        ));
    }

    /**
     * One copy of the post in each named timeline the reader follows, by the account its URL names.
     *
     * @return list<array{Entry, string}>
     */
    private function copiesOf(string $postUrl, string $site, string ...$timelines): array
    {
        return $this->copiesAt(self::MEMBER_DATE, $postUrl, $site, ...$timelines);
    }

    /** @return list<array{Entry, string}> */
    private function copiesAt(string $effectiveDate, string $postUrl, string $site, string ...$timelines): array
    {
        return array_values(array_map(
            function (string $timeline) use ($effectiveDate, $postUrl, $site): array {
                $copy = $this->fixtures->article($this->socialFeed($timeline), 'Post', $effectiveDate, $postUrl);
                $copy->setAuthor(new EntryAuthor('Poster', \dirname($postUrl)));

                return [$copy, $site];
            },
            $timelines,
        ));
    }

    /**
     * One Lemmy post by one author in each named community's RSS feed, each its own item, all of one cross-post group.
     *
     * @return list<array{Entry, string}>
     */
    private function persistCrossPostsIn(string $crossPostHash, string ...$communities): array
    {
        return array_values(array_map(
            function (string $community) use ($crossPostHash): array {
                $page = 'https://lemmy.example/post/' . $crossPostHash . '-' . $community;
                $post = $this->fixtures->article($this->articleFeed($community), 'Post', '2031-05-14 09:00:00', $page);
                $post->setAuthor(new EntryAuthor('Poster', 'https://lemmy.example/u/poster'));
                LemmyPostEntries::linkCrossPost($this->entityManager, $post, $page, $crossPostHash);

                return [$post, 'shared.example'];
            },
            $communities,
        ));
    }

    /** @return list<array{Entry, string}> */
    private function twoArticleSitesSinceTheRise(): array
    {
        return [
            [$this->member($this->articleFeed('alpha'), self::SINCE_THE_RISE), 'alpha.example'],
            [$this->member($this->articleFeed('beta'), self::SINCE_THE_RISE), 'beta.example'],
        ];
    }

    private function fiveStoriesOfThreeArticleFeeds(): void
    {
        $feeds = [$this->articleFeed('alpha'), $this->articleFeed('beta'), $this->articleFeed('gamma')];
        for ($story = 0; $story < 5; ++$story) {
            $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', array_map(
                fn (Feed $feed): array => [$this->member($feed), null],
                $feeds,
            ));
        }
    }

    /** @return list<array{int, int}> each shown story with its source count */
    private function shownStoriesAndSources(): array
    {
        return array_map(
            static fn (RankedStoryModel $story): array => [$story->storyId, $story->outletCount],
            $this->ranked(),
        );
    }

    /** @return array{Entry, Entry} */
    private function persistLemmyCopies(): array
    {
        return LemmyPostEntries::persistCopies(
            $this->entityManager,
            $this->socialFeed('local'),
            $this->socialFeed('all'),
        );
    }

    private function member(Feed $feed, string $effectiveDate = self::MEMBER_DATE): Entry
    {
        return $this->fixtures->entry($feed, 'Story entry', $effectiveDate);
    }

    private function articleFeed(string $name): Feed
    {
        $feed = $this->fixtures->feed($name);
        $this->fixtures->subscribe($this->reader, $feed);

        return $feed;
    }

    private function socialFeed(string $name): Feed
    {
        $feed = $this->fixtures->feed($name, SocialNetwork::Mastodon);
        $this->fixtures->subscribe($this->reader, $feed);

        return $feed;
    }

    /** @return list<int> */
    private function shownStoryIds(): array
    {
        return RankedStoryModel::collectStoryIds($this->ranked());
    }

    /** @return list<RankedStoryModel> */
    private function ranked(): array
    {
        $clock = new MockClock('2031-05-14 12:00:00', 'UTC');
        $readerWindows = TrendingWiring::readerWindows($this->entityManager, $clock);

        return $this->stories()->rankedForUser(
            $readerWindows->loadWindow($this->reader->requireId(), TrendingWindow::Day),
            TrendingStories::MAX_STORIES,
        );
    }

    private function stories(): TrendingStoryRepository
    {
        $stories = $this->entityManager->getRepository(TrendingStory::class);
        self::assertInstanceOf(TrendingStoryRepository::class, $stories);

        return $stories;
    }
}
