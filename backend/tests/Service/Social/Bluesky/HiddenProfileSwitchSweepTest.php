<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Rule;
use App\Entity\SocialAccount;
use App\Entity\SocialFeed;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\InclusionSurface;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Enum\SocialNetwork;
use App\Repository\EntryListRepository;
use App\Repository\EntryStateRepository;
use App\Repository\EntryTwinRepository;
use App\Repository\RefusedProfileSubscriptionRepository;
use App\Repository\SocialAccountRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\SavedPosts\SavedStateMover;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Service\Library\Subscription\SubscriptionService;
use App\Service\Social\Bluesky\HiddenProfileMove;
use App\Service\Social\Bluesky\HiddenProfiles\CachedHiddenProfiles;
use App\Service\Social\Bluesky\HiddenProfileSwitchCursor;
use App\Service\Social\Bluesky\HiddenProfileSwitchSweep;
use App\Service\Social\Bluesky\Model\HiddenProfileModel;
use App\Service\Social\Bluesky\Model\HiddenProfileMoveOutcome;
use App\Service\Social\Bluesky\Model\HiddenProfileSwitchReportModel;
use App\Service\Social\Bluesky\ProfileVisibilityCache;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Model\PrivateFeedModel;
use App\Service\Social\Social\Model\ProfileCallBudgetModel;
use App\Service\Social\Social\PrivateFeeds;
use App\Tests\DbTestCase;
use App\Tests\Support\BlueskyProfiles;
use App\Tests\Support\ConnectsBlueskyAccounts;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\StateMarks;
use App\Tests\Support\StubHiddenProfiles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class HiddenProfileSwitchSweepTest extends DbTestCase
{
    use ConnectsBlueskyAccounts;
    use NamesLabels;
    use SeedsUsers;

    private const string CAROL = 'did:plc:carol';
    private const string NOW = '2026-10-17 12:00:00';
    private const string POST = 'at://did:plc:hczfd45prvqtdrw77256syag/app.bsky.feed.post/3abc';
    private const string RUSTY_OLDER_POST = 'at://did:plc:hczfd45prvqtdrw77256syag/app.bsky.feed.post/2zzz';

    private StubHiddenProfiles $hiddenProfiles;
    private ProfileVisibilityCache $profileVisibility;
    private HiddenProfileSwitchCursor $cursor;
    private MockClock $clock;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hiddenProfiles = new StubHiddenProfiles();
        $this->hiddenProfiles->hide(new HiddenProfileModel(BlueskyProfiles::RUSTY, 'Rusty'));
        $this->profileVisibility = new ProfileVisibilityCache(new ArrayAdapter());
        $this->clock = new MockClock(self::NOW, 'UTC');
        $this->cursor = new HiddenProfileSwitchCursor(new ArrayAdapter(), new NaiveUtcClock($this->clock));
        $this->logger = new RecordingLogger();
    }

    public function testTheFirstSweepGivesTheSubscriberAnAuthorFeedWithTheSameSettings(): void
    {
        $user = $this->user('switch-start@example.test');
        $account = $this->blueskyAccountOf($user);
        $rss = $this->rssSubscription($user);
        $rss->setCustomTitle('Rusty, old');
        $rss->setPosition(7);
        $rss->changeInclusions(new InclusionChange(forYou: false));
        $tag = new Tag($user, 'People');
        $tag->setPosition(0);
        $this->entityManager->persist($tag);
        $rss->addTag($tag, 3);
        $this->entityManager->flush();

        $report = $this->sweep(1);

        self::assertEquals(new HiddenProfileSwitchReportModel(1, 0), $report);
        $this->entityManager->clear();
        $author = $this->authorSubscriptionOf($account);
        self::assertSame('Rusty, old', $author?->getCustomTitle());
        self::assertSame(7, $author->getPosition());
        self::assertFalse($author->isIncludedIn(InclusionSurface::ForYou));
        self::assertTrue($author->isIncludedIn(InclusionSurface::AllItems));
        self::assertSame(
            ['People'],
            array_map(static fn (Tag $each): string => $each->getName(), $author->getTags()->toArray()),
        );
        self::assertNotNull($this->entityManager->find(Subscription::class, $rss->requireId()));
    }

    public function testOnceTheAuthorFeedFetchedTheSavedStateMovesAndTheRssSubscriptionGoes(): void
    {
        $user = $this->user('switch-finish@example.test');
        $account = $this->blueskyAccountOf($user);
        $rss = $this->rssSubscription($user);
        $rssId = $rss->requireId();
        $rssFeedId = $rss->getFeed()->requireId();
        $saved = new EntryState($user, $this->entry($rss->getFeed()));
        StateMarks::markFavorite($saved);
        $saved->hide(new \DateTimeImmutable(self::NOW));
        $this->entityManager->persist($saved);
        $this->entityManager->flush();
        $this->sweep(1);
        $authorFeed = $this->authorSubscriptionOf($account)?->getFeed();
        self::assertNotNull($authorFeed);
        $twin = $this->entry($authorFeed);
        $authorFeed->recordSuccessfulFetch(new \DateTimeImmutable(self::NOW), 15);
        $this->entityManager->flush();

        $report = $this->sweep(1);

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $report);
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Subscription::class, $rssId));
        self::assertNull($this->entityManager->find(Feed::class, $rssFeedId));
        $states = $this->entityManager->getRepository(EntryState::class);
        self::assertInstanceOf(EntryStateRepository::class, $states);
        $moved = $states->findOneForUserEntry($user->requireId(), $twin->requireId());
        self::assertTrue($moved?->isFavorite());
        self::assertTrue($moved->isHidden());
    }

    public function testARuleOnTheRefusedFeedEndsUpOnTheAuthorFeedAlone(): void
    {
        $user = $this->user('switch-muted@example.test');
        $account = $this->blueskyAccountOf($user);
        $rule = $this->ruleOn($this->rssSubscription($user));
        $this->sweep(1);
        $this->fetch($this->authorSubscriptionOf($account)?->getFeed());

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $this->sweep(1));

        $this->entityManager->clear();
        $stored = $this->reload($rule);
        self::assertSame([$this->authorSubscriptionOf($account)?->requireId()], self::chosenIds($stored));
        self::assertFalse($stored->isBackfilling());
    }

    public function testARuleFollowsOntoAnAuthorFeedTheSubscriberFollowedAlready(): void
    {
        $user = $this->user('switch-muted-followed@example.test');
        $account = $this->blueskyAccountOf($user);
        $author = PrivateFeedModel::author(BlueskyProfiles::RUSTY, 'Rusty');
        $this->fetch(self::service(PrivateFeeds::class)->subscribe($account, $author, [])->getFeed());
        $rule = $this->ruleOn($this->rssSubscription($user));

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $this->sweep(1));

        $this->entityManager->clear();
        $stored = $this->reload($rule);
        self::assertSame([$this->authorSubscriptionOf($account)?->requireId()], self::chosenIds($stored));
        self::assertTrue($stored->isBackfilling());
    }

    public function testARuleRestrictedWhileTheMoveWaitsFollowsWhenItFinishes(): void
    {
        $user = $this->user('switch-muted-waiting@example.test');
        $account = $this->blueskyAccountOf($user);
        $rss = $this->rssSubscription($user);
        $this->sweep(1);
        $rule = $this->ruleOn($rss);
        $this->fetch($this->authorSubscriptionOf($account)?->getFeed());

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $this->sweep(1));

        $this->entityManager->clear();
        $stored = $this->reload($rule);
        self::assertSame([$this->authorSubscriptionOf($account)?->requireId()], self::chosenIds($stored));
        self::assertTrue($stored->isBackfilling());
    }

    /** The rule was restricted to the refused feed after the switch began, so only its last step adds the new one. */
    public function testAMovedProfileKeepsItsRuleLabelsAsRuleLabels(): void
    {
        $user = $this->user('switch-labelled@example.test');
        $account = $this->blueskyAccountOf($user);
        $rss = $this->rssSubscription($user);
        $post = $this->entry($rss->getFeed());
        $this->entityManager->persist(new EntryState($user, $post));
        $this->sweep(1);
        $work = $this->labelNamed($user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $rule->restrictToSubscriptions([$rss]);
        $this->attachLabelByRule($work, $post, $rule);
        $authorFeed = $this->authorSubscriptionOf($account)?->getFeed();
        $this->fetch($authorFeed);

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $this->sweep(1));

        $twin = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $authorFeed]);
        self::assertSame([[$twin?->requireId(), $rule->requireId()]], $this->findLabelRows($work));
    }

    public function testALabelTakenOffAnUnreadPostStaysOffInTheAuthorFeed(): void
    {
        $user = $this->user('switch-taken-off@example.test');
        $account = $this->blueskyAccountOf($user);
        $rss = $this->rssSubscription($user);
        $work = $this->labelNamed($user, 'Work');
        $this->markTakenOff($work, $this->entry($rss->getFeed()));
        $this->sweep(1);
        $authorFeed = $this->authorSubscriptionOf($account)?->getFeed();
        $this->fetch($authorFeed);

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $this->sweep(1));

        $twin = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $authorFeed]);
        self::assertSame([$twin?->requireId()], $this->findTakenOffEntryIds($work));
    }

    #[TestWith([true], 'a label was taken off')]
    #[TestWith([false], 'it was shared')]
    public function testAPostReadWithItsWholeFeedStaysReadInTheAuthorFeed(bool $isLabelTakenOff): void
    {
        $user = $this->user('switch-read-feed@example.test');
        $account = $this->blueskyAccountOf($user);
        $rss = $this->rssSubscription($user);
        $rss->setMarkedReadUntil(new \DateTimeImmutable(self::NOW));
        $post = $this->entry($rss->getFeed());
        $isLabelTakenOff
            ? $this->markTakenOff($this->labelNamed($user, 'Work'), $post)
            : EntryShareFixtures::share($this->entityManager, $user, $post, new \DateTimeImmutable(self::NOW));
        $this->entityManager->flush();
        $this->sweep(1);
        $authorFeed = $this->authorSubscriptionOf($account)?->getFeed();
        $this->fetch($authorFeed);

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $this->sweep(1));

        $twin = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $authorFeed]);
        self::assertNotNull($twin);
        $row = self::service(EntryListRepository::class)->getRowForUser($user->requireId(), $twin->requireId());
        self::assertTrue($row->marks->isHidden);
    }

    public function testAFavouriteWithoutATwinInTheAuthorFeedEndsUpInTheSavedFeed(): void
    {
        $user = $this->user('switch-unmatched@example.test');
        $account = $this->blueskyAccountOf($user);
        $rss = $this->rssSubscription($user);
        $at = new \DateTimeImmutable(self::NOW);
        $older = new Entry($rss->getFeed(), self::RUSTY_OLDER_POST, null, 'Older than the first page', $at, $at);
        $this->entityManager->persist($older);
        $favourite = new EntryState($user, $older);
        StateMarks::markFavorite($favourite);
        $this->entityManager->persist($favourite);
        $this->entityManager->flush();
        $this->sweep(1);
        $authorFeed = $this->authorSubscriptionOf($account)?->getFeed();
        self::assertNotNull($authorFeed);
        $this->entry($authorFeed);
        $authorFeed->recordSuccessfulFetch(new \DateTimeImmutable(self::NOW), 15);
        $this->entityManager->flush();

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $this->sweep(1));

        $this->entityManager->clear();
        $savedFeed = $this->entityManager->getRepository(Feed::class)->findOneBy([
            'url' => SavedFeedUrl::buildUrl($user->requireId(), SocialNetwork::Bluesky),
        ]);
        self::assertNotNull($savedFeed);
        $saved = $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $savedFeed]);
        self::assertSame(
            ['Older than the first page'],
            array_map(static fn (Entry $entry): string => $entry->getTitle(), $saved),
        );
        $states = $this->entityManager->getRepository(EntryState::class);
        self::assertInstanceOf(EntryStateRepository::class, $states);
        self::assertTrue($states->findOneForUserEntry($user->requireId(), $saved[0]->requireId())?->isFavorite());
    }

    public function testAStartLooksForTheSubscribersAuthorFeedOnce(): void
    {
        $user = $this->user('switch-start-lookup@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->sweep(1);

        self::assertCount(1, $recorder->queriesMatching('INNER JOIN social_account'));
    }

    public function testAnAuthorFeedNotFetchedYetIsWaitedFor(): void
    {
        $user = $this->user('switch-wait@example.test');
        $this->blueskyAccountOf($user);
        $rss = $this->rssSubscription($user);
        $this->sweep(1);

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 0, 1), $this->sweep(1));
        self::assertNotNull($this->entityManager->find(Subscription::class, $rss->requireId()));
        self::assertSame([[BlueskyProfiles::RUSTY]], $this->hiddenProfiles->asked);
    }

    public function testHiddenProfilesOnEitherSideOfAFullPageOfPublicOnesAllSwitch(): void
    {
        $this->hiddenProfiles->hide(new HiddenProfileModel(self::CAROL, 'Carol'));
        $user = $this->user('switch-behind-public@example.test');
        $user->setMaxSubscriptions(300);
        $account = $this->blueskyAccountOf($user);
        $this->persistRssSubscription($user, self::CAROL);
        $publicActors = array_map(static fn (int $index): string => 'did:plc:public' . $index, range(1, 201));
        foreach ($publicActors as $actor) {
            $this->persistRssSubscription($user, $actor);
        }
        $this->rssSubscription($user);
        $this->profileVisibility->remember($publicActors, []);

        self::assertEquals(new HiddenProfileSwitchReportModel(2, 0), $this->sweep(1));
        self::assertNotNull($this->authorSubscriptionOf($account));
        self::assertSame([[self::CAROL, BlueskyProfiles::RUSTY]], $this->hiddenProfiles->asked);
    }

    public function testAFeedNamingNoActorIsNeverAsked(): void
    {
        $user = $this->user('switch-no-actor@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user, 'not_an_actor!');
        $this->rssSubscription($user);

        $this->sweep(1);

        self::assertSame([[BlueskyProfiles::RUSTY]], $this->hiddenProfiles->asked);
    }

    public function testAnAuthorFeedReadThroughAnotherAccountIsTheOneTheSwitchFinishesOnto(): void
    {
        $user = $this->user('switch-other-account@example.test');
        $default = $this->blueskyAccountOf($user);
        $default->becomeDefault();
        $imported = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::secondBlueskyOf($user));
        $authorFeed = self::service(PrivateFeeds::class)
            ->subscribe($imported, PrivateFeedModel::author(BlueskyProfiles::RUSTY, 'Rusty'), [])
            ->getFeed();
        $authorFeed->recordSuccessfulFetch(new \DateTimeImmutable(self::NOW), 15);
        $rssId = $this->rssSubscription($user)->requireId();

        self::assertEquals(new HiddenProfileSwitchReportModel(0, 1), $this->sweep(1));
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Subscription::class, $rssId));
        self::assertNull($this->authorSubscriptionOf($default));
        self::assertSame(1, $this->entityManager->getRepository(SocialFeed::class)->count([]));
    }

    public function testASubscriberWithoutAnAccountKeepsTheRefusedFeed(): void
    {
        $this->rssSubscription($this->user('switch-no-account@example.test'));

        self::assertEquals(HiddenProfileSwitchReportModel::none(), $this->sweep(1));
        self::assertSame([], $this->hiddenProfiles->asked);
    }

    public function testAProfileFoundPublicIsNotAskedAgain(): void
    {
        $user = $this->user('switch-public@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user, 'did:plc:public');

        $this->sweep(1);
        $this->sweep(1);

        self::assertSame([['did:plc:public']], $this->hiddenProfiles->asked);
    }

    public function testAnUnansweredCheckMovesNothingAndIsAskedAgain(): void
    {
        $user = $this->user('switch-unanswered@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user);
        $failure = new SocialNetworkUnreachableException('down');
        $this->hiddenProfiles->failure = $failure;

        self::assertEquals(HiddenProfileSwitchReportModel::none(), $this->sweep(1));
        self::assertSame('warning', $this->logger->records[0]['level'] ?? null);
        self::assertSame($failure, $this->logger->records[0]['context']['exception'] ?? null);

        $this->hiddenProfiles->failure = null;
        $this->clock->modify('+5 minutes 1 second');

        self::assertEquals(new HiddenProfileSwitchReportModel(1, 0), $this->sweep(1));
    }

    public function testAnUnansweredCheckHoldsTheSwitchForFiveMinutes(): void
    {
        $user = $this->user('switch-unanswered-pause@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user);
        $this->hiddenProfiles->failure = new SocialNetworkUnreachableException('down');
        $this->sweep(1);
        $this->hiddenProfiles->failure = null;
        $this->clock->modify('+4 minutes 59 seconds');

        self::assertEquals(HiddenProfileSwitchReportModel::none(), $this->sweep(1));
        self::assertCount(1, $this->hiddenProfiles->asked);
    }

    public function testAPassThatFindsNothingToDoHoldsTheNextRunForAnHour(): void
    {
        $user = $this->user('switch-idle@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user, 'did:plc:public');
        $this->profileVisibility->remember(['did:plc:public'], []);
        $this->sweep(1);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();
        $this->clock->modify('+59 minutes');
        $this->rssSubscription($user);

        self::assertEquals(HiddenProfileSwitchReportModel::none(), $this->sweep(1));
        self::assertSame([], $this->hiddenProfiles->asked);
        self::assertCount(0, $recorder->queriesMatching(' LIKE '));
    }

    public function testTheIdlePauseExpires(): void
    {
        $user = $this->user('switch-idle-expires@example.test');
        $this->blueskyAccountOf($user);
        $this->sweep(1);
        $this->rssSubscription($user);
        $this->clock->modify('+1 hour');

        self::assertEquals(new HiddenProfileSwitchReportModel(1, 0), $this->sweep(1));
    }

    public function testAPassThatAskedIsNotIdle(): void
    {
        $user = $this->user('switch-asked-not-idle@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user, 'did:plc:public');
        $this->sweep(1);
        $this->rssSubscription($user);

        self::assertEquals(new HiddenProfileSwitchReportModel(1, 0), $this->sweep(1));
    }

    public function testAnEmptyBudgetAsksAndMovesNothing(): void
    {
        $user = $this->user('switch-budget@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user);
        $rusty = new HiddenProfileModel(BlueskyProfiles::RUSTY, 'Rusty');
        $this->profileVisibility->remember([BlueskyProfiles::RUSTY], [BlueskyProfiles::RUSTY => $rusty]);

        $report = $this->sweep(0);
        self::assertEquals(HiddenProfileSwitchReportModel::outOfTime(), $report);
        self::assertSame(RunVerdict::OutOfTime, $report->runVerdict());
        self::assertSame([], $this->hiddenProfiles->asked);
    }

    public function testAnEmptyBudgetWithNothingDueIsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, $this->sweep(0)->runVerdict());
    }

    public function testAPausedCursorIsNothingDueEvenOnAnEmptyBudget(): void
    {
        $user = $this->user('switch-paused@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user);
        $this->cursor->pauseFor('+1 hour');

        self::assertSame(RunVerdict::NothingDue, $this->sweep(0)->runVerdict());
    }

    public function testAMovedSubscriptionIsWorked(): void
    {
        $user = $this->user('switch-worked@example.test');
        $this->blueskyAccountOf($user);
        $this->rssSubscription($user);

        self::assertSame(RunVerdict::Worked, $this->sweep(1)->runVerdict());
    }

    public function testAFullAccountKeepsItsRssFeedAndTheSkipIsLogged(): void
    {
        $user = $this->user('switch-full@example.test');
        $user->setMaxSubscriptions(1);
        $account = $this->blueskyAccountOf($user);
        $this->rssSubscription($user);

        self::assertEquals(HiddenProfileSwitchReportModel::none(), $this->sweep(1));
        self::assertNull($this->authorSubscriptionOf($account));
        self::assertSame('info', $this->logger->records[0]['level'] ?? null);
    }

    public function testAPageNamingACallsWorthOfUnknownProfilesIsTheLastOneRead(): void
    {
        $user = $this->user('switch-enough-unknown@example.test');
        $user->setMaxSubscriptions(300);
        $this->blueskyAccountOf($user);
        $unknownActors = array_map(
            static fn (int $index): string => sprintf('did:plc:unknown%03d', $index),
            range(1, 25),
        );
        $publicActors = array_map(
            static fn (int $index): string => sprintf('did:plc:public%03d', $index),
            range(1, 176),
        );
        foreach ([...$unknownActors, ...$publicActors] as $actor) {
            $this->persistRssSubscription($user, $actor);
        }
        $this->entityManager->flush();
        $this->profileVisibility->remember($publicActors, []);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->sweep(1);

        self::assertCount(1, $recorder->queriesMatching(' LIKE '));
        self::assertSame([$unknownActors], $this->hiddenProfiles->asked);
    }

    public function testOneCallAsksForAPageOfActorsAtMost(): void
    {
        $user = $this->user('switch-one-call@example.test');
        $this->blueskyAccountOf($user);
        $actors = array_map(static fn (int $index): string => sprintf('did:plc:actor%02d', $index), range(1, 26));
        foreach ($actors as $actor) {
            $this->persistRssSubscription($user, $actor);
        }
        $this->entityManager->flush();

        $this->sweep(1);

        self::assertSame([\array_slice($actors, 0, 25)], $this->hiddenProfiles->asked);
    }

    public function testASubscriberAlreadyOnTheAuthorUrlIsSkippedAndTheNextOneStillMoves(): void
    {
        $stuck = $this->user('switch-stuck@example.test');
        $stuckAccount = $this->blueskyAccountOf($stuck);
        $orphan = new Feed(sprintf('social:bluesky:%d:author:%s', $stuckAccount->requireId(), BlueskyProfiles::RUSTY));
        $this->entityManager->persist($orphan);
        $this->entityManager->persist(new Subscription($stuck, $orphan, new \DateTimeImmutable(self::NOW)));
        $rss = $this->rssSubscription($stuck);
        $next = $this->user('switch-next@example.test');
        $nextAccount = $this->blueskyAccountOf($next);
        $this->entityManager->persist(new Subscription($next, $rss->getFeed(), new \DateTimeImmutable(self::NOW)));
        $this->entityManager->flush();

        self::assertEquals(new HiddenProfileSwitchReportModel(1, 0), $this->sweep(1));
        self::assertSame([[BlueskyProfiles::RUSTY]], $this->hiddenProfiles->asked);
        self::assertNotNull($this->authorSubscriptionOf($nextAccount));
        self::assertSame('info', $this->logger->records[0]['level'] ?? null);
        self::assertSame($rss->requireId(), $this->logger->records[0]['context']['subscriptionId'] ?? null);
    }

    public function testAHiddenProfileBehindThePagesOneRunReadsIsReachedByTheNextRun(): void
    {
        $user = $this->user('switch-page-cap@example.test');
        $user->setMaxSubscriptions(700);
        $account = $this->blueskyAccountOf($user);
        $publicActors = array_map(static fn (int $index): string => 'did:plc:public' . $index, range(1, 600));
        foreach ($publicActors as $actor) {
            $this->persistRssSubscription($user, $actor);
        }
        $this->rssSubscription($user);
        $this->profileVisibility->remember($publicActors, []);

        self::assertEquals(HiddenProfileSwitchReportModel::none(), $this->sweep(1));
        self::assertNull($this->authorSubscriptionOf($account));
        self::assertEquals(new HiddenProfileSwitchReportModel(1, 0), $this->sweep(1));
    }

    public function testARunThatReadsTheLastRefusedFeedSendsTheNextRunBackToTheFirst(): void
    {
        $user = $this->user('switch-wrap@example.test');
        $this->blueskyAccountOf($user);
        $actors = array_map(static fn (int $index): string => sprintf('did:plc:actor%02d', $index), range(1, 26));
        foreach ($actors as $actor) {
            $this->persistRssSubscription($user, $actor);
        }
        $this->entityManager->flush();
        $this->sweep(1);
        $this->sweep(1);
        $this->profileVisibility = new ProfileVisibilityCache(new ArrayAdapter());

        $this->sweep(1);

        self::assertSame(
            [\array_slice($actors, 0, 25), [$actors[25]], \array_slice($actors, 0, 25)],
            $this->hiddenProfiles->asked,
        );
    }

    public function testAnUnansweredRunLeavesTheNextRunWhereItBegan(): void
    {
        $user = $this->user('switch-unanswered-cursor@example.test');
        $this->blueskyAccountOf($user);
        $actors = array_map(static fn (int $index): string => sprintf('did:plc:actor%02d', $index), range(1, 26));
        foreach ($actors as $actor) {
            $this->persistRssSubscription($user, $actor);
        }
        $this->entityManager->flush();
        $this->hiddenProfiles->failure = new SocialNetworkUnreachableException('down');
        $this->sweep(1);
        $this->hiddenProfiles->failure = null;
        $this->clock->modify('+5 minutes 1 second');

        $this->sweep(1);

        self::assertSame([\array_slice($actors, 0, 25), \array_slice($actors, 0, 25)], $this->hiddenProfiles->asked);
    }

    public function testOneRunMovesAFewProfilesKnownHiddenAndTheNextRunTheRest(): void
    {
        $user = $this->user('switch-move-cap@example.test');
        $user->setMaxSubscriptions(100);
        $this->blueskyAccountOf($user);
        $hidden = [];
        foreach (range(1, 21) as $index) {
            $did = sprintf('did:plc:hidden%02d', $index);
            $hidden[$did] = new HiddenProfileModel($did, 'Hidden ' . $index);
            $this->persistRssSubscription($user, $did);
        }
        $this->entityManager->flush();
        $this->profileVisibility->remember(array_keys($hidden), $hidden);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        self::assertEquals(new HiddenProfileSwitchReportModel(20, 0), $this->sweep(1));
        self::assertCount(1, $recorder->queriesMatching(' LIKE '));
        self::assertEquals(new HiddenProfileSwitchReportModel(1, 0), $this->sweep(1));
        self::assertSame([], $this->hiddenProfiles->asked);
    }

    public function testAMoveForASubscriberWhoseAccountWentIsSkipped(): void
    {
        $rss = $this->rssSubscription($this->user('switch-account-gone@example.test'));

        self::assertSame(
            HiddenProfileMoveOutcome::Skipped,
            $this->move()->move($rss, new HiddenProfileModel(BlueskyProfiles::RUSTY, 'Rusty')),
        );
    }

    private function ruleOn(Subscription $subscription): Rule
    {
        $at = new \DateTimeImmutable(self::NOW);
        $rule = new Rule(
            $subscription->getUser(),
            RuleAction::Mute,
            RuleConditionKind::Words,
            'post',
            'post',
            $at,
        );
        $rule->restrictToSubscriptions([$subscription]);
        $this->entityManager->persist($rule);
        $this->entityManager->flush();

        return $rule;
    }

    /** A first fetch that brought one post. */
    private function fetch(?Feed $feed): void
    {
        self::assertNotNull($feed);
        $this->entry($feed);
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::NOW), 15);
        $this->entityManager->flush();
    }

    private function reload(Rule $rule): Rule
    {
        $stored = $this->entityManager->find(Rule::class, $rule->requireId());
        self::assertNotNull($stored);

        return $stored;
    }

    /** @return list<int> */
    private static function chosenIds(Rule $rule): array
    {
        return array_map(static fn (Subscription $each): int => $each->requireId(), $rule->getSubscriptions());
    }

    private function sweep(int $calls): HiddenProfileSwitchReportModel
    {
        return (new HiddenProfileSwitchSweep(
            self::service(RefusedProfileSubscriptionRepository::class),
            new CachedHiddenProfiles($this->hiddenProfiles, $this->profileVisibility),
            $this->profileVisibility,
            $this->cursor,
            $this->move(),
            $this->logger,
        ))->sweep(ProfileCallBudgetModel::calls($calls));
    }

    private function move(): HiddenProfileMove
    {
        return new HiddenProfileMove(
            self::service(SocialAccountRepository::class),
            self::service(PrivateFeeds::class),
            self::service(EntryTwinRepository::class),
            self::service(SavedStateMover::class),
            self::service(SubscriptionService::class),
            self::service(RuleEditor::class),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function rssSubscription(User $user, string $did = BlueskyProfiles::RUSTY): Subscription
    {
        $subscription = $this->persistRssSubscription($user, $did);
        $this->entityManager->flush();

        return $subscription;
    }

    private function persistRssSubscription(User $user, string $did): Subscription
    {
        $now = new \DateTimeImmutable(self::NOW);
        $url = 'https://bsky.app/profile/' . $did . '/rss';
        $feed = new Feed($url);
        $feed->recordFailedFetch($now, $url . ': HTTP 403', 60);
        $this->entityManager->persist($feed);
        $subscription = new Subscription($user, $feed, $now);
        $this->entityManager->persist($subscription);

        return $subscription;
    }

    private function entry(Feed $feed): Entry
    {
        $at = new \DateTimeImmutable(self::NOW);
        $entry = new Entry($feed, self::POST, null, 'Post', $at, $at);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function authorSubscriptionOf(SocialAccount $account): ?Subscription
    {
        $feed = $this->entityManager->getRepository(Feed::class)->findOneBy([
            'url' => sprintf('social:bluesky:%d:author:%s', $account->requireId(), BlueskyProfiles::RUSTY),
        ]);

        return null === $feed
            ? null
            : $this->entityManager->getRepository(Subscription::class)->findOneBy(['feed' => $feed]);
    }
}
