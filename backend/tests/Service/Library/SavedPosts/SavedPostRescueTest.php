<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\SavedPosts;

use App\Entity\BackedUpReadMark;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryOrigin;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Rule;
use App\Entity\SavedEntryOrigin;
use App\Entity\SocialLike;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryRepository;
use App\Repository\EntryShareRepository;
use App\Repository\EntryStateRepository;
use App\Repository\SavedEntryOriginRepository;
use App\Repository\SavedPostRepository;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\SavedPosts\SavedFeeds;
use App\Service\Library\SavedPosts\SavedPostRescue;
use App\Service\Library\SavedPosts\SavedStateMover;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Service\Library\Subscription\SubscriptionService;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\SavedPostFixtures;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\StateMarks;
use App\Tests\Support\UserFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SavedPostRescueTest extends DbTestCase
{
    use NamesLabels;

    private const string AT = SavedPostFixtures::AT;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->newUser('rescue@example.test');
    }

    public function testAFavouriteOfAnRssFeedMovesToSavedFromFeedsWithItsOriginAndTheRestGoes(): void
    {
        $feed = $this->feed('https://heise.example/feed.xml', 'Heise');
        $feed->setFaviconUrl('https://heise.example/favicon.ico');
        $subscription = $this->subscribe($this->user, $feed);
        $favourite = $this->entry($feed, 'fav', 'https://heise.example/1');
        $this->entry($feed, 'plain', 'https://heise.example/2');
        StateMarks::markFavorite($this->state($this->user, $favourite));
        $this->entityManager->flush();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $saved = $this->savedFeed(null);
        $copies = $this->entriesOf($saved);
        self::assertCount(1, $copies);
        self::assertSame('fav', $copies[0]->getGuid());
        self::assertTrue($this->stateOf($copies[0])->isFavorite());
        self::assertEquals(new EntryOrigin('Heise', 'https://heise.example/favicon.ico'), $this->originOf($copies[0]));
        self::assertNull($this->feedAt('https://heise.example/feed.xml'));
        self::assertSame('Saved articles', $saved->getTitle());
    }

    public function testAKeptPostOfABlueskyProfileFeedKeepsItsPosterAndItsLike(): void
    {
        $feed = $this->feed('https://bsky.app/profile/did:plc:bob/rss', 'Bob');
        $feed->setSiteUrl('https://bsky.app/profile/did:plc:bob');
        $feed->setImageUrl('https://cdn.example/bob.jpg');
        $subscription = $this->subscribe($this->user, $feed);
        $kept = $this->entry(
            $feed,
            'at://did:plc:bob/app.bsky.feed.post/1',
            'https://bsky.app/profile/did:plc:bob/post/1',
        );
        StateMarks::markKept($this->state($this->user, $kept));
        $item = CanonicalItems::buildItem(CanonicalItemKind::Bluesky, 'at://did:plc:bob/app.bsky.feed.post/1');
        $this->entityManager->persist($item);
        $kept->linkTo($item);
        $account = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($this->user));
        $likedAt = new \DateTimeImmutable(self::AT);
        $this->entityManager->persist(new SocialLike($this->user, $item, $account, 'at://like/1', $likedAt));
        $this->entityManager->flush();
        $itemId = $item->requireId();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $copy = $this->entriesOf($this->savedFeed(SocialNetwork::Bluesky))[0];
        self::assertSame('Bob', $copy->getAuthor()->getName());
        self::assertSame('https://bsky.app/profile/did:plc:bob', $copy->getAuthor()->getProfileUrl());
        self::assertSame('https://cdn.example/bob.jpg', $copy->getAuthor()->getAvatarUrl());
        self::assertTrue($this->stateOf($copy)->isKept());
        self::assertSame($itemId, $copy->getCanonicalItem()?->requireId());
        self::assertSame(1, $this->entityManager->getRepository(SocialLike::class)->count([]));
        self::assertNull($this->originOf($copy));
    }

    public function testASharedPostOfABlueskyProfileFeedMovesToTheCopyWithItsSharedInstant(): void
    {
        $feed = $this->feed('https://bsky.app/profile/did:plc:bob/rss', 'Bob');
        $subscription = $this->subscribe($this->user, $feed);
        $shared = $this->entry(
            $feed,
            'at://did:plc:bob/app.bsky.feed.post/2',
            'https://bsky.app/profile/did:plc:bob/post/2',
        );
        $sharedAt = new \DateTimeImmutable('2026-10-02T10:00:00Z');
        EntryShareFixtures::share($this->entityManager, $this->user, $shared, $sharedAt);
        $this->entityManager->flush();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $copy = $this->entriesOf($this->savedFeed(SocialNetwork::Bluesky))[0];
        self::assertEquals($sharedAt, $this->sharedAtOf($copy->requireId()));
    }

    public function testALabelledPostMovesToTheSavedFeedWithItsLabelAndDate(): void
    {
        $feed = $this->feed('https://labelled.example/feed.xml', 'Labelled');
        $subscription = $this->subscribe($this->user, $feed);
        $labelled = $this->entry($feed, 'labelled', 'https://labelled.example/1');
        $this->entry($feed, 'plain', 'https://labelled.example/2');
        $labeledAt = new \DateTimeImmutable('2026-10-02T10:00:00Z');
        $this->attachLabel($this->labelNamed($this->user, 'Work'), $labelled, $labeledAt);

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $copies = $this->entriesOf($this->savedFeed(null));
        self::assertSame(['labelled'], self::guidsOf($copies));
        self::assertEquals([new NamedLabelModel('Work', $labeledAt)], $this->labelsOn($copies[0]));
        self::assertNull($this->feedAt('https://labelled.example/feed.xml'));
    }

    public function testUnsubscribingLeavesAPostWithOnlyARuleLabelBehind(): void
    {
        $feed = $this->feed('https://labelled.example/feed.xml', 'Labelled');
        $subscription = $this->subscribe($this->user, $feed);
        $byHand = $this->entry($feed, 'by-hand', 'https://labelled.example/1');
        $byRule = $this->entry($feed, 'by-rule', 'https://labelled.example/2');
        $work = $this->labelNamed($this->user, 'Work');
        $this->attachLabel($work, $byHand);
        $this->attachLabelByRule($work, $byRule, $this->persistLabelingRule($work));

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        self::assertSame(['by-hand'], self::guidsOf($this->entriesOf($this->savedFeed(null))));
        self::assertNull($this->feedAt('https://labelled.example/feed.xml'));
    }

    public function testAFavouriteKeepsTheLabelOfARuleOnAllFeedsAndRemovingThatRuleTakesOnlyItsOwn(): void
    {
        $feed = $this->feed('https://labelled.example/feed.xml', 'Labelled');
        $subscription = $this->subscribe($this->user, $feed);
        $byRule = $this->favourite($feed, 'by-rule', 'https://labelled.example/1');
        $byHand = $this->favourite($feed, 'by-hand', 'https://labelled.example/2');
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $this->attachLabelByRule($work, $byRule, $rule);
        $this->attachLabel($work, $byHand);

        $this->service()->unsubscribe($subscription);

        $ruleId = $rule->requireId();
        $savedIds = $this->savedEntryIdsByGuid();
        self::assertSame(
            [[$savedIds['by-rule'], $ruleId], [$savedIds['by-hand'], null]],
            $this->findLabelRows($work),
        );

        $this->removeRule($ruleId);

        self::assertSame([[$savedIds['by-hand'], null]], $this->findLabelRows($work));
    }

    public function testAFavouriteKeepsTheLabelOfARuleOnTheFeedItLeaves(): void
    {
        $feed = $this->feed('https://labelled.example/feed.xml', 'Labelled');
        $subscription = $this->subscribe($this->user, $feed);
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $rule->restrictToSubscriptions([$subscription]);
        $this->attachLabelByRule($work, $this->favourite($feed, 'by-rule', 'https://labelled.example/1'), $rule);

        $this->service()->unsubscribe($subscription);

        $expected = [[$this->savedEntryIdsByGuid()['by-rule'], null]];
        self::assertSame($expected, $this->findLabelRows($work));

        $this->removeRule($rule->requireId());

        self::assertSame($expected, $this->findLabelRows($work));
    }

    public function testATwinInAKeptFeedTheRuleChoseTakesTheLabelAsTheRules(): void
    {
        $leaving = $this->feed('https://twin-leaving.example/feed.xml', 'Leaving');
        $kept = $this->feed('https://twin-kept.example/feed.xml', 'Kept');
        $subscription = $this->subscribe($this->user, $leaving);
        $keptSubscription = $this->subscribe($this->user, $kept);
        $twin = $this->entry($kept, 'b', 'https://news.example/twin');
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $rule->restrictToSubscriptions([$subscription, $keptSubscription]);
        $this->attachLabelByRule($work, $this->favourite($leaving, 'a', 'https://news.example/twin'), $rule);

        $this->service()->unsubscribe($subscription);

        self::assertSame([[$twin->requireId(), $rule->requireId()]], $this->findLabelRows($work));
    }

    public function testAProfileTitleLongerThanThePosterColumnIsCutTo255Characters(): void
    {
        $feed = $this->feed('https://bsky.app/profile/did:plc:long/rss', str_repeat('é', 300));
        $subscription = $this->subscribe($this->user, $feed);
        $longPost = $this->entry($feed, 'at://did:plc:long/app.bsky.feed.post/1', null);
        StateMarks::markKept($this->state($this->user, $longPost));
        $this->entityManager->flush();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $copy = $this->entriesOf($this->savedFeed(SocialNetwork::Bluesky))[0];
        self::assertSame(str_repeat('é', 255), $copy->getAuthor()->getName());
    }

    public function testAnRssTitleLongerThan255CharactersIsCutInTheOrigin(): void
    {
        $feed = $this->feed('https://long.example/feed.xml', str_repeat('ü', 300));
        $subscription = $this->subscribe($this->user, $feed);
        StateMarks::markFavorite($this->state($this->user, $this->entry($feed, 'long', null)));
        $this->entityManager->flush();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $copy = $this->entriesOf($this->savedFeed(null))[0];
        self::assertSame(str_repeat('ü', 255), $this->originOf($copy)?->title);
    }

    public function testThePostSavedTwiceIsMergedIntoOneCopyWithBothFlags(): void
    {
        $home = $this->feed('https://first.example/feed.xml', 'First');
        $list = $this->feed('https://second.example/feed.xml', 'Second');
        $first = $this->subscribe($this->user, $home);
        $second = $this->subscribe($this->user, $list);
        StateMarks::markFavorite($this->state($this->user, $this->entry($home, 'same-guid', null)));
        StateMarks::markKept($this->state($this->user, $this->entry($list, 'same-guid', null)));
        $this->entityManager->flush();

        $this->service()->unsubscribeAll([$first, $second]);
        $this->entityManager->clear();

        $copies = $this->entriesOf($this->savedFeed(null));
        self::assertCount(1, $copies);
        self::assertTrue($this->stateOf($copies[0])->isFavorite());
        self::assertTrue($this->stateOf($copies[0])->isKept());
    }

    public function testThePostStillInAFeedTheUserKeepsTakesTheFlagsAndNothingIsCopied(): void
    {
        $leaving = $this->feed('https://leaving.example/feed.xml', 'Leaving');
        $kept = $this->feed('https://kept.example/feed.xml', 'Kept');
        $subscription = $this->subscribe($this->user, $leaving);
        $this->subscribe($this->user, $kept);
        $original = $this->entry($leaving, 'a', 'https://news.example/story');
        $twin = $this->entry($kept, 'b', 'https://news.example/story');
        StateMarks::markFavorite($this->state($this->user, $original));
        $this->entityManager->flush();
        $twinId = $twin->requireId();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        self::assertNull($this->feedAt(SavedFeedUrl::buildUrl($this->user->requireId(), null)));
        self::assertTrue($this->stateOfId($twinId)->isFavorite());
    }

    public function testATwinWithAStateOfItsOwnAlsoTakesTheReadMark(): void
    {
        $leaving = $this->feed('https://read-leaving.example/feed.xml', 'Leaving');
        $kept = $this->feed('https://read-kept.example/feed.xml', 'Kept');
        $subscription = $this->subscribe($this->user, $leaving);
        $this->subscribe($this->user, $kept);
        $original = $this->entry($leaving, 'a', 'https://news.example/read');
        $twin = $this->entry($kept, 'b', 'https://news.example/read');
        $state = $this->state($this->user, $original);
        StateMarks::markKept($state);
        $state->hide(new \DateTimeImmutable(self::AT));
        $this->state($this->user, $twin);
        $this->entityManager->flush();
        $twinId = $twin->requireId();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $twinState = $this->stateOfId($twinId);
        self::assertTrue($twinState->isKept());
        self::assertTrue($twinState->isHidden());
        self::assertEquals(new \DateTimeImmutable(self::AT), $twinState->getHiddenAt());
    }

    public function testALegacyReadMarkArrivesReadOnANewCopyWithItsInstantUnknown(): void
    {
        $feed = $this->feed('https://legacy.example/feed.xml', 'Legacy');
        $subscription = $this->subscribe($this->user, $feed);
        $state = $this->state($this->user, $this->entry($feed, 'legacy', null));
        StateMarks::markFavorite($state);
        $state->restoreReadMark(new BackedUpReadMark(true, null));
        $this->entityManager->flush();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $copyState = $this->stateOf($this->entriesOf($this->savedFeed(null))[0]);
        self::assertTrue($copyState->isHidden());
        self::assertNull($copyState->getHiddenAt());
    }

    public function testALegacyReadMarkArrivesReadOnAnUnreadTwin(): void
    {
        $twinId = $this->unsubscribeFromATwinOf(
            new BackedUpReadMark(true, null),
            new BackedUpReadMark(false, null),
        );

        $twinState = $this->stateOfId($twinId);
        self::assertTrue($twinState->isHidden());
        self::assertNull($twinState->getHiddenAt());
    }

    public function testAnAlreadyReadTwinKeepsItsOwnReadInstant(): void
    {
        $twinReadAt = new \DateTimeImmutable('2026-10-01 08:00:00');
        $twinId = $this->unsubscribeFromATwinOf(
            new BackedUpReadMark(true, new \DateTimeImmutable(self::AT)),
            new BackedUpReadMark(true, $twinReadAt),
        );

        $twinState = $this->stateOfId($twinId);
        self::assertTrue($twinState->isHidden());
        self::assertEquals($twinReadAt, $twinState->getHiddenAt());
    }

    public function testAFeedAnotherReaderKeepsLosesOnlyTheFlagsThatMoved(): void
    {
        $shared = $this->feed('https://shared.example/feed.xml', 'Shared');
        $other = $this->newUser('rescue-other@example.test');
        $subscription = $this->subscribe($this->user, $shared);
        $this->subscribe($other, $shared);
        $original = $this->entry($shared, 'shared', 'https://shared.example/1');
        $state = $this->state($this->user, $original);
        StateMarks::markFavorite($state);
        $state->hide(new \DateTimeImmutable(self::AT));
        $this->entityManager->flush();
        $originalId = $original->requireId();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $left = $this->stateOfId($originalId);
        self::assertFalse($left->isFavorite());
        self::assertTrue($left->isHidden());
        $copy = $this->entriesOf($this->savedFeed(null))[0];
        self::assertTrue($this->stateOf($copy)->isFavorite());
        self::assertTrue($this->stateOf($copy)->isHidden());
    }

    public function testUnsubscribingASavedFeedDeletesItsPostsForGood(): void
    {
        $feed = $this->feed('https://gone.example/feed.xml', 'Gone');
        $subscription = $this->subscribe($this->user, $feed);
        StateMarks::markFavorite($this->state($this->user, $this->entry($feed, 'fav', null)));
        $this->entityManager->flush();
        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();
        $saved = $this->entityManager->getRepository(Subscription::class)->findOneBy(['user' => $this->user]);
        self::assertNotNull($saved);

        $this->service()->unsubscribe($saved);
        $this->entityManager->clear();

        $feeds = $this->entityManager->getRepository(Feed::class);
        self::assertSame(0, $feeds->count(['sourceFormat' => SourceFormat::SAVED]));
        self::assertSame(0, $this->entityManager->getRepository(Entry::class)->count(['guid.value' => 'fav']));
    }

    public function testTwoArticlesSharingAGuidUnderDifferentUrlsAreBothKept(): void
    {
        $first = $this->feed('https://first-blog.example/feed.xml', 'First blog');
        $second = $this->feed('https://second-blog.example/feed.xml', 'Second blog');
        $firstSubscription = $this->subscribe($this->user, $first);
        $secondSubscription = $this->subscribe($this->user, $second);
        $hello = $this->entry($first, '1', 'https://first-blog.example/hello');
        StateMarks::markFavorite($this->state($this->user, $hello));
        $other = $this->entry($second, '1', 'https://second-blog.example/other');
        StateMarks::markKept($this->state($this->user, $other));
        $this->entityManager->flush();
        $secondId = $second->requireId();

        $this->service()->unsubscribeAll([$firstSubscription, $secondSubscription]);
        $this->entityManager->clear();

        $copies = $this->entriesOf($this->savedFeed(null));
        self::assertSame(['1', '1#' . $secondId], self::guidsOf($copies));
        self::assertSame('https://second-blog.example/other', $copies[1]->getUrl());
        self::assertTrue($this->stateOf($copies[0])->isFavorite());
        self::assertTrue($this->stateOf($copies[1])->isKept());
        self::assertFalse($this->stateOf($copies[1])->isFavorite());
    }

    public function testARenamedGuidThatItsOwnFeedAlsoCarriesIsCopiedOnceWithBothFlags(): void
    {
        $earlier = $this->feed('https://earlier.example/feed.xml', 'Earlier');
        $earlierSubscription = $this->subscribe($this->user, $earlier);
        StateMarks::markFavorite($this->state($this->user, $this->entry($earlier, 'a', 'https://earlier.example/a')));
        $this->entityManager->flush();
        $this->service()->unsubscribe($earlierSubscription);
        $feed = $this->feed('https://later.example/feed.xml', 'Later');
        $subscription = $this->subscribe($this->user, $feed);
        $renamedGuid = 'a#' . $feed->requireId();
        $renamed = $this->entry($feed, $renamedGuid, 'https://later.example/a');
        StateMarks::markFavorite($this->state($this->user, $renamed));
        StateMarks::markKept($this->state($this->user, $this->entry($feed, 'a', 'https://later.example/a')));
        $this->entityManager->flush();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        $copies = $this->entriesOf($this->savedFeed(null));
        self::assertSame(['a', $renamedGuid], self::guidsOf($copies));
        self::assertTrue($this->stateOf($copies[1])->isFavorite());
        self::assertTrue($this->stateOf($copies[1])->isKept());
        self::assertEquals(new EntryOrigin('Later', null), $this->originOf($copies[1]));
    }

    public function testABulkUnsubscribeThatAlsoDropsTheSavedFeedRescuesIntoAFreshOne(): void
    {
        $old = $this->feed('https://old.example/feed.xml', 'Old');
        $oldSubscription = $this->subscribe($this->user, $old);
        StateMarks::markFavorite($this->state($this->user, $this->entry($old, 'old-fav', null)));
        $this->entityManager->flush();
        $this->service()->unsubscribe($oldSubscription);
        $saved = $this->entityManager->getRepository(Subscription::class)->findOneBy(['user' => $this->user]);
        self::assertNotNull($saved);
        $feed = $this->feed('https://new.example/feed.xml', 'New');
        $subscription = $this->subscribe($this->user, $feed);
        StateMarks::markFavorite($this->state($this->user, $this->entry($feed, 'new-fav', null)));
        $this->entityManager->flush();

        $this->service()->unsubscribeAll([$saved, $subscription]);
        $this->entityManager->clear();

        $copies = $this->entriesOf($this->savedFeed(null));
        self::assertSame(['new-fav'], self::guidsOf($copies));
        self::assertTrue($this->stateOf($copies[0])->isFavorite());
    }

    public function testTheCopiesAreIndexedOnlyWhenTheCallerAsksAfterItsCommit(): void
    {
        $feed = $this->feed('https://indexed.example/feed.xml', 'Indexed');
        $subscription = $this->subscribe($this->user, $feed);
        StateMarks::markFavorite($this->state($this->user, $this->entry($feed, 'one', 'https://indexed.example/1')));
        StateMarks::markKept($this->state($this->user, $this->entry($feed, 'two', 'https://indexed.example/2')));
        $this->entry($feed, 'plain', 'https://indexed.example/3');
        $this->entityManager->flush();
        $writer = new RecordingSearchIndexWriter();
        $rescue = $this->rescueIndexingInto($writer);

        $copyIds = $rescue->rescueFrom([$subscription]);

        self::assertCount(2, $copyIds);
        self::assertSame([], self::upsertedIds($writer));

        $rescue->indexCopies($copyIds);

        $indexedIds = self::upsertedIds($writer);
        sort($indexedIds);
        $expected = $copyIds;
        sort($expected);
        self::assertSame($expected, $indexedIds);
    }

    public function testNothingFlaggedCreatesNoSavedFeed(): void
    {
        $feed = $this->feed('https://unflagged.example/feed.xml', 'Unflagged');
        $subscription = $this->subscribe($this->user, $feed);
        $this->entry($feed, 'plain', null);
        $this->entityManager->flush();

        $this->service()->unsubscribe($subscription);

        self::assertSame(0, $this->entityManager->getRepository(Subscription::class)->count(['user' => $this->user]));
    }

    /** @return int the twin's id, after the feed holding the kept original was left and the manager cleared */
    private function unsubscribeFromATwinOf(BackedUpReadMark $originalRead, BackedUpReadMark $twinRead): int
    {
        $leaving = $this->feed('https://twin-leaving.example/feed.xml', 'Leaving');
        $kept = $this->feed('https://twin-kept.example/feed.xml', 'Kept');
        $subscription = $this->subscribe($this->user, $leaving);
        $this->subscribe($this->user, $kept);
        $original = $this->entry($leaving, 'a', 'https://news.example/twin');
        $twin = $this->entry($kept, 'b', 'https://news.example/twin');
        $originalState = $this->state($this->user, $original);
        StateMarks::markKept($originalState);
        $originalState->restoreReadMark($originalRead);
        $this->state($this->user, $twin)->restoreReadMark($twinRead);
        $this->entityManager->flush();
        $twinId = $twin->requireId();

        $this->service()->unsubscribe($subscription);
        $this->entityManager->clear();

        return $twinId;
    }

    private function newUser(string $email): User
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        return (new UserFactory($this->entityManager, $hasher))->create($email);
    }

    private function feed(string $url, string $title): Feed
    {
        $feed = new Feed($url);
        $feed->setTitle($title);
        $this->entityManager->persist($feed);

        return $feed;
    }

    private function subscribe(User $user, Feed $feed): Subscription
    {
        $subscription = new Subscription($user, $feed, new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    private function entry(Feed $feed, string $guid, ?string $url): Entry
    {
        return SavedPostFixtures::entry($this->entityManager, $feed, $guid, $url);
    }

    private function favourite(Feed $feed, string $guid, string $url): Entry
    {
        $entry = $this->entry($feed, $guid, $url);
        StateMarks::markFavorite($this->state($this->user, $entry));
        $this->entityManager->flush();

        return $entry;
    }

    /** @return array<string, int> */
    private function savedEntryIdsByGuid(): array
    {
        $idsByGuid = [];
        foreach ($this->entriesOf($this->savedFeed(null)) as $copy) {
            $idsByGuid[$copy->getGuid()] = $copy->requireId();
        }

        return $idsByGuid;
    }

    private function removeRule(int $ruleId): void
    {
        $rule = $this->entityManager->find(Rule::class, $ruleId);
        self::assertNotNull($rule);
        $editor = self::getContainer()->get(RuleEditor::class);
        self::assertInstanceOf(RuleEditor::class, $editor);
        $editor->remove($rule);
    }

    private function state(User $user, Entry $entry): EntryState
    {
        return SavedPostFixtures::state($this->entityManager, $user, $entry);
    }

    private function savedFeed(?SocialNetwork $network): Feed
    {
        $feed = $this->feedAt(SavedFeedUrl::buildUrl($this->user->requireId(), $network));
        self::assertNotNull($feed);

        return $feed;
    }

    private function feedAt(string $url): ?Feed
    {
        return $this->entityManager->getRepository(Feed::class)->findOneBy(['url' => $url]);
    }

    /**
     * @param list<Entry> $copies
     *
     * @return list<string>
     */
    private static function guidsOf(array $copies): array
    {
        return array_map(static fn (Entry $copy): string => $copy->getGuid(), $copies);
    }

    /** @return list<Entry> */
    private function entriesOf(Feed $feed): array
    {
        return $this->entityManager->getRepository(Entry::class)
            ->findBy(['feed' => $feed], ['id' => 'ASC']);
    }

    private function sharedAtOf(int $entryId): ?\DateTimeImmutable
    {
        /** @var EntryShareRepository $shares */
        $shares = $this->entityManager->getRepository(EntryShare::class);

        return $shares->findSharedAt($this->user->requireId(), $entryId);
    }

    /** @return list<NamedLabelModel> */
    private function labelsOn(Entry $entry): array
    {
        /** @var EntryLabelRepository $entryLabels */
        $entryLabels = $this->entityManager->getRepository(EntryLabel::class);
        $entryId = $entry->requireId();

        return $entryLabels->findDatedLabelsByEntryIds($this->user->requireId(), [$entryId])[$entryId] ?? [];
    }

    private function stateOf(Entry $entry): EntryState
    {
        return $this->stateOfId($entry->requireId());
    }

    private function stateOfId(int $entryId): EntryState
    {
        /** @var EntryStateRepository $states */
        $states = $this->entityManager->getRepository(EntryState::class);
        $state = $states->findOneForUserEntry($this->user->requireId(), $entryId);
        self::assertNotNull($state);

        return $state;
    }

    private function originOf(Entry $copy): ?EntryOrigin
    {
        /** @var SavedEntryOriginRepository $origins */
        $origins = $this->entityManager->getRepository(SavedEntryOrigin::class);

        return $origins->originsByEntryIds([$copy->requireId()])[$copy->requireId()] ?? null;
    }

    /** @return list<int> */
    private static function upsertedIds(RecordingSearchIndexWriter $writer): array
    {
        $ids = [];
        foreach ($writer->upserts as $documents) {
            foreach ($documents as $document) {
                $ids[] = $document->id;
            }
        }

        return $ids;
    }

    private function rescueIndexingInto(RecordingSearchIndexWriter $writer): SavedPostRescue
    {
        $container = self::getContainer();
        /** @var SavedPostRepository $savedPosts */
        $savedPosts = $container->get(SavedPostRepository::class);
        /** @var SavedFeeds $savedFeeds */
        $savedFeeds = $container->get(SavedFeeds::class);
        /** @var SavedStateMover $stateMover */
        $stateMover = $container->get(SavedStateMover::class);
        /** @var EntryRepository $entries */
        $entries = $container->get(EntryRepository::class);

        return new SavedPostRescue(
            $savedPosts,
            $savedFeeds,
            $stateMover,
            $entries,
            EntryIndexers::with($writer),
        );
    }

    private function service(): SubscriptionService
    {
        /** @var SubscriptionService $service */
        $service = self::getContainer()->get(SubscriptionService::class);

        return $service;
    }
}
