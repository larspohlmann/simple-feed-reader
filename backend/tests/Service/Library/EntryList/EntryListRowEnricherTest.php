<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EntryList;

use App\Entity\CanonicalItem;
use App\Entity\Category;
use App\Entity\DiscussionVote;
use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\EntryLabel;
use App\Entity\EntryOrigin;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\PostCommunity;
use App\Entity\SavedEntryOrigin;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\ShareEnrichment;
use App\Entity\SocialAccount;
use App\Entity\SocialLike;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CommentsLoad;
use App\Enum\FeedPlatform;
use App\Enum\ShareEnrichmentKind;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Enum\TrendingWindow;
use App\Enum\VoteScore;
use App\Repository\EntryListRow;
use App\Repository\EntryListRowDiscussion;
use App\Repository\EntryListRowLemmy;
use App\Repository\EntryListRowMarks;
use App\Repository\EntryListRowSocial;
use App\Repository\EntryListRowSubscription;
use App\Repository\LinkCardRepository;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\TrendingFixtures;

final class EntryListRowEnricherTest extends DbTestCase
{
    use SeedsUsers;

    private const string POST = 'https://mastodon.social/@Gargron/';

    private Feed $feed;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->feed = new Feed('https://f.test/' . uniqid('', true));
        $this->entityManager->persist($this->feed);
        $this->user = $this->user('enricher@example.com');
        $this->entityManager->persist(
            new Subscription($this->user, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();
    }

    public function testARowGainsItsCategoriesInDeclaredOrderItsSavedSearchesAndItsLinkCardsInPostOrder(): void
    {
        $entry = $this->entry('full');
        $this->category($entry, 1, 'World');
        $this->category($entry, 0, 'Politics');
        $this->card($entry, 1, 'https://b.test/');
        $this->card($entry, 0, 'https://a.test/');
        $older = $this->savedSearchWithMember('climate', $entry);
        $newer = $this->savedSearchWithMember('rocket', $entry);

        $enrichment = $this->enrich([$this->row($entry)])[0]->enrichment;

        self::assertSame(['Politics', 'World'], $enrichment->categories);
        self::assertSame(
            [$newer->requireId(), $older->requireId()],
            array_column($enrichment->groupings->savedSearches, 'id'),
        );
        self::assertSame(
            ['id' => $newer->requireId(), 'slug' => $newer->getSlug(), 'term' => 'rocket'],
            $enrichment->groupings->savedSearches[0],
        );
        self::assertSame(['https://a.test/', 'https://b.test/'], $this->urlsOf($enrichment->linkCards));
    }

    public function testARootGainsItsChainAndARootWithoutOneGainsNone(): void
    {
        $threaded = $this->entry('threaded');
        $this->card($threaded, 0, 'https://root.test/');
        $continuation = $this->entry('continuation');
        $continuation->setParent($threaded);
        $threaded->selectDiscussionCounts()->recordSelfReplyCount(1);
        $this->linkCards()->append(
            $continuation,
            [SharedLinks::of($this->entityManager, new LinkCardContent('https://reply.test/', 'R', null, null, 'S'))],
        );
        $this->entityManager->flush();
        $lone = $this->entry('lone');

        $rows = $this->enrich([$this->row($threaded), $this->row($lone)]);

        self::assertSame(['https://root.test/'], $this->urlsOf($rows[0]->enrichment->linkCards));
        self::assertCount(1, $rows[0]->enrichment->threadPosts);
        self::assertSame('https://x.test/continuation', $rows[0]->enrichment->threadPosts[0]->url);
        self::assertSame('https://reply.test/', $rows[0]->enrichment->threadPosts[0]->linkCard?->url);
        self::assertSame([], $rows[1]->enrichment->threadPosts);
    }

    private function linkCards(): LinkCardRepository
    {
        $repository = self::getContainer()->get(LinkCardRepository::class);
        self::assertInstanceOf(LinkCardRepository::class, $repository);

        return $repository;
    }

    /**
     * @param list<LinkCardContent> $cards
     *
     * @return list<string>
     */
    private function urlsOf(array $cards): array
    {
        return array_map(static fn (LinkCardContent $card): string => $card->url, $cards);
    }

    public function testEachRowAndEachDuplicateGainsOnlyItsOwnEnrichment(): void
    {
        $survivor = $this->entry('survivor');
        $duplicate = $this->entry('duplicate');
        $bare = $this->entry('bare');
        $this->category($survivor, 0, 'Politics');
        $this->category($duplicate, 0, 'Tech');
        $this->card($duplicate, 0, 'https://dup.test/');
        $search = $this->savedSearchWithMember('climate', $duplicate);

        $rows = $this->enrich([$this->row($survivor, [$this->row($duplicate)]), $this->row($bare)]);

        self::assertSame(['Politics'], $rows[0]->enrichment->categories);
        self::assertSame([], $rows[0]->enrichment->groupings->savedSearches);
        self::assertSame([], $rows[0]->enrichment->linkCards);
        $duplicateEnrichment = $rows[0]->duplicates[0]->enrichment;
        self::assertSame(['Tech'], $duplicateEnrichment->categories);
        self::assertSame([$search->requireId()], array_column($duplicateEnrichment->groupings->savedSearches, 'id'));
        self::assertSame(['https://dup.test/'], $this->urlsOf($duplicateEnrichment->linkCards));
        self::assertEquals([[], [], []], [
            $rows[1]->enrichment->categories,
            $rows[1]->enrichment->groupings->savedSearches,
            $rows[1]->enrichment->linkCards,
        ]);
    }

    public function testEachFoldedShareGainsOnlyItsOwnEnrichment(): void
    {
        $article = $this->entry('shared-article');
        $share = $this->entry('share');
        $this->category($share, 0, 'Tech');

        $rows = $this->enrich([$this->row($article)->withFoldedShares([$this->row($share)])]);

        self::assertSame([], $rows[0]->enrichment->categories);
        self::assertSame(['Tech'], $rows[0]->foldedShares[0]->enrichment->categories);
    }

    public function testADuplicateGainsItsOwnLabels(): void
    {
        $survivor = $this->entry('survivor-labelled');
        $duplicate = $this->entry('duplicate-labelled');
        $label = new Label($this->user, 'Archive');
        $this->entityManager->persist($label);
        $this->entityManager->persist(
            new EntryLabel($label, $duplicate, new \DateTimeImmutable('2026-12-24T10:00:00Z')),
        );
        $this->entityManager->flush();

        $rows = $this->enrich([$this->row($survivor, [$this->row($duplicate)])]);

        self::assertSame([], $rows[0]->enrichment->groupings->labels);
        self::assertSame(
            [['id' => $label->requireId(), 'name' => 'Archive', 'color' => null, 'icon' => null]],
            $rows[0]->duplicates[0]->enrichment->groupings->labels,
        );
    }

    public function testAnotherUsersSavedSearchIsNotShown(): void
    {
        $entry = $this->entry('foreign');
        $this->savedSearchWithMember('climate', $entry);

        $rows = $this->enricher()->enrich([$this->row($entry)], $this->user('stranger@example.com')->requireId());

        self::assertSame([], $rows[0]->enrichment->groupings->savedSearches);
    }

    public function testAPostIsPendingWhileItsEnrichmentIsNotDone(): void
    {
        $blueskyPost = $this->queued('bluesky', ShareEnrichmentKind::AppView);
        $linkPost = $this->queued('link', ShareEnrichmentKind::LinkCards);
        $done = $this->queued('done', ShareEnrichmentKind::LinkCards);
        $unqueued = $this->entry('unqueued');
        $this->entityManager->flush();
        $this->markDone($done);

        $rows = $this->enrich(array_map($this->row(...), [$blueskyPost, $linkPost, $done, $unqueued]));

        self::assertSame(
            [true, true, false, false],
            array_map(static fn (EntryListRow $row): bool => $row->enrichment->pending, $rows),
        );
    }

    public function testOnlyATopLevelRowIsPendingNeverADuplicate(): void
    {
        $survivor = $this->queued('survivor', ShareEnrichmentKind::LinkCards);
        $duplicate = $this->queued('duplicate', ShareEnrichmentKind::AppView);
        $settled = $this->entry('settled');
        $pendingDuplicate = $this->queued('pending-duplicate', ShareEnrichmentKind::AppView);

        $rows = $this->enrich([
            $this->row($survivor, [$this->row($duplicate)]),
            $this->row($settled, [$this->row($pendingDuplicate)]),
        ]);

        self::assertTrue($rows[0]->enrichment->pending);
        self::assertFalse($rows[0]->duplicates[0]->enrichment->pending);
        self::assertFalse($rows[1]->enrichment->pending);
        self::assertFalse($rows[1]->duplicates[0]->enrichment->pending);
    }

    public function testASavedArticleGainsItsOriginAndAnyOtherEntryGainsNone(): void
    {
        $saved = $this->savedEntry('saved');
        $plain = $this->entry('plain-origin');
        $this->entityManager->persist(new SavedEntryOrigin($saved, new EntryOrigin('Heise', 'https://h.test/f.ico')));
        $this->entityManager->flush();

        $rows = $this->enrich([$this->row($saved), $this->row($plain)]);

        self::assertEquals(new EntryOrigin('Heise', 'https://h.test/f.ico'), $rows[0]->enrichment->origin);
        self::assertNull($rows[1]->enrichment->origin);
    }

    public function testAPageCostsOneQueryPerLookup(): void
    {
        $first = $this->queued('first', ShareEnrichmentKind::LinkCards);
        $second = $this->savedEntry('second');
        $duplicate = $this->entry('second-duplicate');
        $this->category($first, 0, 'Tech');
        $this->category($duplicate, 0, 'Science');
        $this->card($second, 0, 'https://a.test/');
        $this->savedSearchWithMember('climate', $first);
        $lemmy = $this->lemmyPost('lemmy', 99);
        $recorder = $this->recorder();

        $this->enrich([$this->row($first), $this->row($second, [$this->row($duplicate)]), $this->row($lemmy)]);

        $queries = implode("\n", $recorder->queries());
        self::assertCount(9, $recorder->queries(), $queries);
        $tables = [
            'entry_category',
            'entry_label',
            'saved_search_entry',
            'link_card',
            'share_enrichment',
            'saved_entry_origin',
            'social_account',
            'lemmy_post',
            'trending_story_entry',
        ];
        foreach ($tables as $table) {
            self::assertCount(1, $recorder->queriesSelectingFrom($table), $table . ":\n" . $queries);
        }
    }

    public function testAPageWithoutSelfRepliesLooksUpNoChain(): void
    {
        $recorder = $this->recorder();

        $this->enrich([$this->row($this->entry('unthreaded'))]);

        self::assertSame([], $recorder->queriesSelectingFrom('entry'));
    }

    public function testAPageWalksItsChainsOneQueryPerLevel(): void
    {
        $first = $this->entry('first');
        $second = $this->entry('second');
        foreach ([$first, $second] as $root) {
            $continuation = $this->entry($root->getGuid() . '-continuation');
            $continuation->setParent($root);
            $root->selectDiscussionCounts()->recordSelfReplyCount(1);
        }
        $this->entityManager->flush();
        $recorder = $this->recorder();

        $rows = $this->enrich([$this->row($first), $this->row($second)]);

        self::assertCount(1, $rows[0]->enrichment->threadPosts);
        self::assertCount(1, $rows[1]->enrichment->threadPosts);
        self::assertCount(2, $recorder->queriesSelectingFrom('entry'));
    }

    public function testAPageWithoutASavedArticleLooksUpNoOrigins(): void
    {
        $recorder = $this->recorder();

        $this->enrich([$this->row($this->entry('unsaved'))]);

        self::assertSame([], $recorder->queriesMatching('saved_entry_origin'));
    }

    public function testAPostOnANetworkTheUserHasAnAccountOnCarriesItsSocialStateAndLike(): void
    {
        $account = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->user));
        $mastodon = $this->mastodonFeed();
        $liked = $this->postOn($mastodon, self::POST . '1');
        $unliked = $this->postOn($mastodon, self::POST . '2');
        $article = $this->entry('article');
        $this->likeOf($account, $this->user, $liked);

        $rows = $this->enrich([$this->row($liked, [$this->row($unliked)]), $this->row($article)]);

        self::assertEquals(
            new EntryListRowSocial(SocialNetwork::Mastodon, true, true),
            $rows[0]->enrichment->social,
        );
        self::assertEquals(
            new EntryListRowSocial(SocialNetwork::Mastodon, false, true),
            $rows[0]->duplicates[0]->enrichment->social,
        );
        self::assertNull($rows[1]->enrichment->social);
    }

    public function testAPostsRepliesAreItsDiscussionAndAnArticleKeepsItsOwn(): void
    {
        $post = $this->postOn($this->mastodonFeed(), self::POST . '4');
        $article = $this->entry('article');

        $rows = $this->enrich([$this->row($post), $this->row($article)]);

        self::assertEquals(
            new EntryListRowDiscussion(self::POST . '4', CommentsLoad::Auto),
            $rows[0]->enrichment->discussion,
        );
        self::assertNull($rows[1]->enrichment->discussion);
    }

    public function testASubstackPostsCommentsAreItsDiscussion(): void
    {
        $feed = new Feed('https://joe.substack.com/feed');
        $feed->recordTraits($feed->getTraits()->withPlatform(FeedPlatform::Substack));
        $this->entityManager->persist($feed);
        $post = $this->postOn($feed, 'https://joe.substack.com/p/one-post');
        $page = $this->postOn($feed, 'https://joe.substack.com/podcast');

        $rows = $this->enrich([$this->row($post), $this->row($page)]);

        self::assertEquals(
            new EntryListRowDiscussion('https://joe.substack.com/p/one-post', CommentsLoad::Auto),
            $rows[0]->enrichment->discussion,
        );
        self::assertNull($rows[1]->enrichment->discussion);
    }

    public function testMyOwnPostSaysSoAndSomeoneElsesDoesNot(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->user));
        $ownFeed = new Feed('https://mastodon.example/@alice.rss');
        $this->entityManager->persist($ownFeed);
        $own = $this->postOn($ownFeed, 'https://mastodon.example/@alice/1');
        $foreign = $this->postOn($this->mastodonFeed(), self::POST . '7');

        $rows = $this->enrich([$this->row($own), $this->row($foreign)]);

        self::assertEquals(
            new EntryListRowSocial(SocialNetwork::Mastodon, false, true, isOwn: true),
            $rows[0]->enrichment->social,
        );
        self::assertEquals(
            new EntryListRowSocial(SocialNetwork::Mastodon, false, true),
            $rows[1]->enrichment->social,
        );
    }

    public function testMyOwnPostSaysSoWhenIHaveAnAccountOnEachNetwork(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($this->user));
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->user));
        $ownFeed = new Feed('https://mastodon.example/@alice.rss');
        $this->entityManager->persist($ownFeed);
        $own = $this->postOn($ownFeed, 'https://mastodon.example/@alice/1');

        self::assertEquals(
            new EntryListRowSocial(SocialNetwork::Mastodon, false, true, isOwn: true),
            $this->enrich([$this->row($own)])[0]->enrichment->social,
        );
    }

    public function testAnotherUsersLikeNeverShowsAsLiked(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->user));
        $stranger = $this->user('social-stranger@example.com');
        $strangerAccount = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($stranger));
        $post = $this->postOn($this->mastodonFeed(), self::POST . '5');
        $this->likeOf($strangerAccount, $stranger, $post);

        $social = $this->enrich([$this->row($post)])[0]->enrichment->social;

        self::assertEquals(
            new EntryListRowSocial(SocialNetwork::Mastodon, false, true),
            $social,
        );
    }

    public function testWithoutAnAccountOnItsNetworkAPostCannotBeLiked(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($this->user));
        $post = $this->postOn($this->mastodonFeed(), self::POST . '3');

        self::assertEquals(
            new EntryListRowSocial(SocialNetwork::Mastodon, false, false),
            $this->enrich([$this->row($post)])[0]->enrichment->social,
        );
    }

    public function testTheLikeLookupIsOneQueryHoweverManyPostsThePageHolds(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->user));
        $feed = $this->mastodonFeed();
        $single = [$this->row($this->postOn($feed, self::POST . '4'))];
        $many = array_map(
            fn (int $number): EntryListRow => $this->row($this->postOn($feed, self::POST . 'many' . $number)),
            range(1, 5),
        );

        $recorder = $this->recorder();
        $this->enrich($single);
        $singleCount = \count($recorder->queries());
        $recorder = $this->recorder();
        $this->enrich($many);

        self::assertSame(8, $singleCount);
        self::assertCount($singleCount, $recorder->queries(), implode("\n", $recorder->queries()));
        self::assertCount(1, $recorder->queriesSelectingFrom('social_like'));
    }

    public function testAPageOfPlainArticlesLooksUpNoSocialAccounts(): void
    {
        $recorder = $this->recorder();

        $this->enrich([$this->row($this->entry('plain-one')), $this->row($this->entry('plain-two'))]);

        self::assertSame([], $recorder->queriesSelectingFrom('social_account'));
        self::assertSame([], $recorder->queriesSelectingFrom('social_like'));
    }

    public function testAPageWithAPostLooksUpTheSocialAccountsOnce(): void
    {
        $post = $this->postOn($this->mastodonFeed(), self::POST . '6');
        $recorder = $this->recorder();

        $this->enrich([$this->row($post), $this->row($this->entry('plain-three'))]);

        self::assertCount(1, $recorder->queriesSelectingFrom('social_account'));
        self::assertSame([], $recorder->queriesSelectingFrom('social_like'));
    }

    public function testALemmyPostCarriesTheReadersStoredVote(): void
    {
        $account = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->user));
        $entry = $this->lemmyPost('up', 11);
        $this->voteOn($entry, $account, VoteScore::Up);

        self::assertSame(VoteScore::Up, $this->enrich([$this->row($entry)])[0]->enrichment->lemmy?->myVote);
    }

    public function testALemmyPostTheReaderHasNotVotedOnCarriesNone(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->user));

        $rows = $this->enrich([$this->row($this->lemmyPost('unvoted', 12))]);

        self::assertSame(VoteScore::None, $rows[0]->enrichment->lemmy?->myVote);
    }

    public function testWithoutALemmyAccountALemmyPostCarriesNoVote(): void
    {
        $rows = $this->enrich([$this->row($this->lemmyPost('no-account', 13))]);

        self::assertNull($rows[0]->enrichment->lemmy?->myVote);
    }

    public function testAPlainArticleCarriesNoVoteEvenWithALemmyAccount(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->user));

        $rows = $this->enrich([$this->row($this->entry('article-for-voter'))]);

        self::assertNull($rows[0]->enrichment->lemmy?->myVote);
    }

    public function testAnAccountThatNeedsReconnectingStillCarriesTheVote(): void
    {
        $account = SocialAccounts::lemmyOf($this->user);
        $account->markNeedsReconnect();
        SocialFeeds::persistedAccount($this->entityManager, $account);
        $entry = $this->lemmyPost('reconnect', 14);
        $this->voteOn($entry, $account, VoteScore::Down);

        self::assertSame(VoteScore::Down, $this->enrich([$this->row($entry)])[0]->enrichment->lemmy?->myVote);
    }

    public function testAnotherUsersVoteIsNotTheReaders(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->user));
        $other = $this->user('other-voter@example.com');
        $otherAccount = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($other));
        $entry = $this->lemmyPost('shared-post', 15);
        $this->voteOn($entry, $otherAccount, VoteScore::Up, $other);

        self::assertSame(VoteScore::None, $this->enrich([$this->row($entry)])[0]->enrichment->lemmy?->myVote);
    }

    public function testTheVotesOfAPageAreOneQueryHoweverManyLemmyPostsItHolds(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->user));
        $rows = [
            $this->row($this->lemmyPost('page-one', 21)),
            $this->row($this->lemmyPost('page-two', 22)),
            $this->row($this->lemmyPost('page-three', 23)),
        ];
        $recorder = $this->recorder();

        $this->enrich($rows);

        self::assertCount(1, $recorder->queriesSelectingFrom('discussion_vote'));
        self::assertCount(1, $recorder->queriesSelectingFrom('social_account'));
    }

    public function testAPageWithoutLemmyPostsAsksForNoVotes(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->user));
        $recorder = $this->recorder();

        $rows = $this->enrich([$this->row($this->entry('no-lemmy-here'))]);

        self::assertSame([], $recorder->queriesSelectingFrom('discussion_vote'));
        self::assertNull($rows[0]->enrichment->lemmy?->myVote);
    }

    public function testALemmyPostCarriesItsScoreAndCommunityWithoutAnAccount(): void
    {
        $entry = $this->lemmyPost('scored', 31);
        $entry->getCanonicalItem()?->recordScore(7);
        LemmyPostEntries::storeCommunity(
            $this->entityManager,
            $entry->getCanonicalItem() ?? self::fail('linked'),
            PostCommunity::fromIdentityAndUrl('Technology@lemmy.world', 'https://lemmy.world/c/technology'),
        );

        $lemmy = $this->enrich([$this->row($entry)])[0]->enrichment->lemmy;

        self::assertSame(7, $lemmy?->score);
        self::assertSame('technology@lemmy.world', $lemmy->community?->identity);
        self::assertNull($lemmy->myVote);
    }

    public function testAPostInItsOwnCommunityFeedCarriesNoCommunityButItsScore(): void
    {
        $lemmy = $this->enrichedLemmyIn('https://lemmy.world/feeds/c/technology.xml');

        self::assertNotNull($lemmy);
        self::assertNull($lemmy->community);
        self::assertSame(7, $lemmy->score);
    }

    public function testAPostInALemmyUserFeedCarriesItsCommunity(): void
    {
        $lemmy = $this->enrichedLemmyIn('https://lemmy.world/feeds/u/alice.xml');

        self::assertSame('technology@lemmy.world', $lemmy?->community?->identity);
    }

    public function testTheOwnCommunityFeedMatchesWhateverCaseTheFeedUrlHas(): void
    {
        $lemmy = $this->enrichedLemmyIn('https://lemmy.world/feeds/c/Technology.xml');

        self::assertNull($lemmy?->community);
    }

    public function testAVoteOnlyPostInACommunityFeedCarriesNoCommunity(): void
    {
        $feed = new Feed('https://lemmy.world/feeds/c/technology.xml');
        $this->entityManager->persist($feed);
        $entry = LemmyPostEntries::buildEntry($feed, 'https://lemmy.world/post/78', 'vote-only');
        $this->entityManager->persist(LemmyPostEntries::linkItem($entry, 'https://lemmy.world/post/78'));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();
        $account = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->user));
        $this->voteOn($entry, $account, VoteScore::Up);

        $lemmy = $this->enrich([$this->row($entry)])[0]->enrichment->lemmy;

        self::assertNull($lemmy?->community);
        self::assertSame(VoteScore::Up, $lemmy?->myVote);
    }

    public function testAPostInAnotherCommunitysFeedCarriesItsCommunity(): void
    {
        $lemmy = $this->enrichedLemmyIn('https://lemmy.world/feeds/c/news.xml');

        self::assertSame('technology@lemmy.world', $lemmy?->community?->identity);
    }

    public function testAnEntryWithoutALemmyPostRowCarriesNoLemmy(): void
    {
        self::assertNull($this->enrich([$this->row($this->entry('plain-one'))])[0]->enrichment->lemmy);
    }

    public function testTheLemmyPostsOfAPageAreOneQuery(): void
    {
        $rows = [$this->row($this->lemmyPost('l-one', 41)), $this->row($this->lemmyPost('l-two', 42))];
        $recorder = $this->recorder();

        $this->enrich($rows);

        self::assertCount(1, $recorder->queriesMatching('lemmy_post'));
    }

    public function testNoRowsStayNoRowsWithoutAQuery(): void
    {
        $recorder = $this->recorder();

        self::assertSame([], $this->enrich([]));

        self::assertSame([], $recorder->queries());
    }

    public function testTheStateOfAPageLooksUpItsGroupingsAndSocialStateButNoContent(): void
    {
        $queued = $this->queued('state-queued', ShareEnrichmentKind::LinkCards);
        $saved = $this->savedEntry('state-saved');
        $this->category($queued, 0, 'Tech');
        $this->card($saved, 0, 'https://a.test/');
        $queued->selectDiscussionCounts()->recordSelfReplyCount(1);
        $this->entityManager->flush();
        $lemmy = $this->lemmyPost('state-lemmy', 98);
        $recorder = $this->recorder();

        $this->enricher()->enrichState(
            [$this->row($queued), $this->row($saved), $this->row($lemmy)],
            $this->user->requireId(),
        );

        $queries = implode("\n", $recorder->queries());
        $tables = ['entry_label', 'saved_search_entry', 'trending_story_entry', 'social_account', 'lemmy_post'];
        foreach ($tables as $table) {
            self::assertCount(1, $recorder->queriesSelectingFrom($table), $table . ":\n" . $queries);
        }
        self::assertCount(5, $recorder->queries(), $queries);
    }

    public function testTheStateOfARowCarriesItsGroupingsLikeAndVote(): void
    {
        $mastodonAccount = SocialFeeds::persistedAccount(
            $this->entityManager,
            SocialAccounts::mastodonOf($this->user),
        );
        $lemmyAccount = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->user));
        $liked = $this->postOn($this->mastodonFeed(), self::POST . 'state');
        $this->likeOf($mastodonAccount, $this->user, $liked);
        $voted = $this->lemmyPost('state-voted', 97);
        $this->voteOn($voted, $lemmyAccount, VoteScore::Up);
        $article = $this->entry('state-article');
        $search = $this->savedSearchWithMember('climate', $article);

        $rows = $this->enricher()->enrichState(
            [$this->row($liked), $this->row($voted), $this->row($article)],
            $this->user->requireId(),
        );

        self::assertEquals(new EntryListRowSocial(SocialNetwork::Mastodon, true, true), $rows[0]->enrichment->social);
        self::assertSame(VoteScore::Up, $rows[1]->enrichment->lemmy?->myVote);
        self::assertSame([$search->requireId()], array_column($rows[2]->enrichment->groupings->savedSearches, 'id'));
    }

    public function testTheStoriesOfAPageCostTheSameQueriesHoweverManyItNames(): void
    {
        $single = [$this->row($this->entryInAStory('story-single'))];
        $many = array_map(
            fn (int $number): EntryListRow => $this->row($this->entryInAStory('story-' . $number)),
            range(1, 10),
        );

        $recorder = $this->recorder();
        $this->enricher()->enrichState($single, $this->user->requireId());
        $singleCount = \count($recorder->queries());
        $recorder = $this->recorder();
        $rows = $this->enricher()->enrichState($many, $this->user->requireId());

        self::assertCount($singleCount, $recorder->queries(), implode("\n", $recorder->queries()));
        self::assertCount(10, array_unique(array_map(
            static fn (EntryListRow $row): ?int => $row->enrichment->groupings->story?->id,
            $rows,
        )));
        foreach ($rows as $row) {
            self::assertSame(2, $row->enrichment->groupings->story?->entryCount);
        }
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return list<EntryListRow>
     */
    private function enrich(array $rows): array
    {
        return $this->enricher()->enrich($rows, $this->user->requireId());
    }

    private function enricher(): EntryListRowEnricher
    {
        $enricher = self::getContainer()->get(EntryListRowEnricher::class);
        self::assertInstanceOf(EntryListRowEnricher::class, $enricher);

        return $enricher;
    }

    private function recorder(): QueryRecorder
    {
        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        return $recorder;
    }

    private function entry(string $guid): Entry
    {
        $now = new \DateTimeImmutable('2026-07-02T00:00:00Z');
        $entry = new Entry($this->feed, $guid, 'https://x.test/' . $guid, $guid, $now, $now);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function entryInAStory(string $guid): Entry
    {
        $entry = $this->entry($guid);
        (new TrendingFixtures($this->entityManager, $this->user))
            ->story(TrendingWindow::Day, '2026-07-02 00:00:00', $entry, $this->entry($guid . '-other'));

        return $entry;
    }

    private function savedEntry(string $guid): Entry
    {
        $feed = new Feed(SavedFeedUrl::buildUrl($this->user->requireId(), null));
        $feed->setSourceFormat(SourceFormat::SAVED);
        $this->entityManager->persist($feed);

        return $this->postOn($feed, 'https://x.test/' . $guid);
    }

    private function mastodonFeed(): Feed
    {
        $feed = new Feed('https://mastodon.social/@Gargron.rss');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    private function postOn(Feed $feed, string $url): Entry
    {
        $now = new \DateTimeImmutable('2026-10-13T00:00:00Z');
        $entry = new Entry($feed, $url, $url, 'Post', $now, $now);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();
        CanonicalItems::linkAsIngested($this->entityManager, $entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function enrichedLemmyIn(string $feedUrl): ?EntryListRowLemmy
    {
        $feed = new Feed($feedUrl);
        $this->entityManager->persist($feed);
        $entry = LemmyPostEntries::buildEntry($feed, 'https://lemmy.world/post/77', 'own-feed-' . $feedUrl);
        $item = LemmyPostEntries::linkItem($entry, 'https://lemmy.world/post/77');
        $item->recordScore(7);
        $this->entityManager->persist($item);
        $this->entityManager->persist($entry);
        LemmyPostEntries::storeCommunity(
            $this->entityManager,
            $item,
            PostCommunity::fromIdentityAndUrl('Technology@lemmy.world', 'https://lemmy.world/c/technology'),
        );

        return $this->enrich([$this->row($entry)])[0]->enrichment->lemmy;
    }

    private function lemmyPost(string $guid, int $postId): Entry
    {
        $entry = LemmyPostEntries::buildEntry($this->feed, 'https://lemmy.example/post/' . $postId, $guid);
        $this->entityManager->persist(LemmyPostEntries::linkItem($entry, 'https://lemmy.example/post/' . $postId));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function voteOn(Entry $entry, SocialAccount $account, VoteScore $score, ?User $voter = null): void
    {
        $this->entityManager->persist(new DiscussionVote(
            $voter ?? $this->user,
            self::requireItem($entry),
            $account,
            $score,
            new \DateTimeImmutable('2026-11-14 10:00:00'),
        ));
        $this->entityManager->flush();
    }

    private function likeOf(SocialAccount $account, User $user, Entry $entry): void
    {
        $likedAt = new \DateTimeImmutable('2026-10-13 10:00:00');
        $this->entityManager->persist(new SocialLike($user, self::requireItem($entry), $account, '1', $likedAt));
        $this->entityManager->flush();
    }

    private static function requireItem(Entry $entry): CanonicalItem
    {
        $item = $entry->getCanonicalItem();
        self::assertNotNull($item, 'A vote or a like needs the entry\'s item.');

        return $item;
    }

    private function category(Entry $entry, int $position, string $label): void
    {
        $category = new Category(strtolower($label), '');
        $this->entityManager->persist($category);
        $this->entityManager->persist(new EntryCategory($entry, $category, $position, $label));
        $this->entityManager->flush();
    }

    private function card(Entry $entry, int $position, string $url): void
    {
        $link = SharedLinks::of($this->entityManager, new LinkCardContent($url, 'T', null, null, 'S'));
        $this->entityManager->persist(new LinkCard($entry, $position, $link));
        $this->entityManager->flush();
    }

    private function savedSearchWithMember(string $term, Entry $entry): SavedSearch
    {
        $search = new SavedSearch($this->user, $term, false);
        $this->entityManager->persist($search);
        $this->entityManager->flush();
        $search->setSlug($search->requireId() . '-' . $term);
        $this->entityManager->persist(
            new SavedSearchEntry($search, $entry, new \DateTimeImmutable('2026-09-22T10:00:00')),
        );
        $this->entityManager->flush();

        return $search;
    }

    private function queued(string $guid, ShareEnrichmentKind $kind): Entry
    {
        $entry = $this->entry($guid);
        $this->entityManager->persist(new ShareEnrichment($entry, $kind, new \DateTimeImmutable('2026-10-10')));
        $this->entityManager->flush();

        return $entry;
    }

    private function markDone(Entry $entry): void
    {
        $enrichments = PostEnrichers::enrichments($this->entityManager);
        $claimedAt = new \DateTimeImmutable('2026-10-10');
        $enrichments->markDone($enrichments->claim($enrichments->findBy(['entry' => $entry]), $claimedAt), $claimedAt);
    }

    /** @param list<EntryListRow> $duplicates */
    private function row(Entry $entry, array $duplicates = []): EntryListRow
    {
        return new EntryListRow(
            $entry,
            new EntryListRowSubscription(1, 'S'),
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
            $duplicates,
        );
    }
}
