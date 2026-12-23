<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Entity\Entry;
use App\Entity\EntryText;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\Model\MutedTermFeedsModel;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Service\Library\Mute\MutedTermBackfill;
use App\Service\Library\Mute\MutedTermEditor;
use App\Service\Library\Mute\MutedTermLock;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutedTermLockProbe;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SimulatedFailure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;

final class MutedTermBackfillTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private MutedTermBackfill $backfill;
    private MutedEntryMatcher $matcher;
    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new MockClock('2026-11-29 12:00:00');
        $this->matcher = ArrivedEntriesWiring::buildMatcher($this->entityManager, $this->clock);
        $mutedTerms = $this->entityManager->getRepository(MutedTerm::class);
        self::assertInstanceOf(MutedTermRepository::class, $mutedTerms);
        $mutedEntries = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);
        $this->backfill = new MutedTermBackfill(
            $mutedTerms,
            $mutedEntries,
            new MutedTermCandidateRepository($this->entityManager),
            $this->matcher,
            new MutedTermLock($this->locks()),
            $this->entityManager,
            $this->clock,
        );
    }

    public function testBackfillMutesExistingEntriesAndFinishes(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, 'Plain');
        $muted = $this->persistEntry($feed, '(g+) x');
        $this->persistEntry($feed, 'Other');
        $term = $this->startBackfill($alice, MutedTermKind::Words, '(g+)');

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$muted->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadTerm($term)->isBackfilling());
        self::assertTrue($report->caughtUp);
        self::assertSame(1, $report->termsSwept);
        self::assertSame(1, $report->candidatesScanned);
        self::assertSame(1, $report->entriesMuted);
    }

    public function testABackfillMutesOlderEntriesByCategory(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $tagged = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($tagged, 'Sponsored');
        $this->persistEntry($feed, 'Sponsored');
        $this->startBackfill($alice, MutedTermKind::Category, 'sponsor*');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$tagged->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillSkipsEntriesOfFeedsTheUserDoesNotFollow(): void
    {
        $followed = $this->persistFeed();
        $stranger = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $followed);
        $this->persistEntry($stranger, '(g+) elsewhere');
        $this->startBackfill($alice, MutedTermKind::Words, '(g+)');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([], $this->findMutedEntryIds());
    }

    public function testBackfillMutesATitleWhoseCaseDiffersOutsideAscii(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Über alles');
        $this->startBackfill($alice, MutedTermKind::Words, 'über');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$entry->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillMutesATitleWithARunOfSpacesTheTermCollapses(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Elon  Musk buys');
        $this->startBackfill($alice, MutedTermKind::Words, 'Elon Musk');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$entry->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillMutesOnlyTheEntriesWhoseWholeTitleIsATitleTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $exact = $this->persistEntry($feed, 'Weekly  ROUNDUP');
        $this->persistEntry($feed, 'The Weekly Roundup is back');
        $summarised = $this->persistEntry($feed, 'Monday');
        $summarised->recordText($summarised->getText()->withSummary('Weekly Roundup'));
        $this->entityManager->flush();
        $this->startBackfill($alice, MutedTermKind::Title, 'weekly roundup');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$exact->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillMatchesLikeWildcardsInATermLiterally(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '1000 off');
        $this->persistEntry($feed, '100xxoff');
        $literal = $this->persistEntry($feed, 'Today 100%_off! only');
        $this->startBackfill($alice, MutedTermKind::Words, '100%_off!');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$literal->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillMutesAWildcardTermAndKeepsItsLiteralWordEdge(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Bitcoin fällt');
        $this->persistEntry($feed, 'Coinbase news');
        $this->startBackfill($alice, MutedTermKind::Words, '*coin');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$entry->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillStillMutesATermWithoutAPrefilterFragment(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Is a b here');
        $this->persistEntry($feed, 'Is ab here');
        $this->startBackfill($alice, MutedTermKind::Words, 'a b');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$entry->requireId()], $this->findMutedEntryIds());
    }

    /** The prefilter reads the raw summary, so a word split by inline markup escapes it; arrival still mutes it. */
    public function testBackfillMissesAWordSplitByInlineMarkupThatArrivalMutes(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Match report');
        $entry->recordText(new EntryText('<p>Bay<b>ern</b> won</p>'));
        $this->entityManager->flush();
        $this->startBackfill($alice, MutedTermKind::Words, 'bayern');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([], $this->findMutedEntryIds());
        self::assertSame([$entry->requireId()], $this->matcher->matchArrived([$entry]));
    }

    public function testBackfillMutesAnAccountOnANetworkFeedOnly(): void
    {
        $network = $this->persistFeed(NetworkFeedSubscriptions::MASTODON_PROFILE);
        $plain = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $network);
        $this->subscribe($alice, $plain);
        $post = $this->persistEntry($network, 'Hello', 'https://mastodon.social/@troll');
        $this->persistEntry($plain, 'Hello', 'https://mastodon.social/@troll');
        $this->startBackfill($alice, MutedTermKind::Account, '@troll');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$post->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillStopsAtTheDeadlineAndResumesFromItsMark(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $term = $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $term->startBackfillUpTo(5000);
        $this->entityManager->flush();

        $stopped = $this->backfill->sweep($this->deadlineIn(-1));

        self::assertSame(MutedTermBackfill::ID_SPAN, $this->reloadTerm($term)->getMatchedUpToEntryId());
        self::assertFalse($stopped->caughtUp);
        self::assertSame(1, $stopped->termsSwept);

        $resumed = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame(5000, $this->reloadTerm($term)->getMatchedUpToEntryId());
        self::assertTrue($resumed->caughtUp);
    }

    public function testARestrictedTermReachesAFarPostInOneSlice(): void
    {
        $chosen = $this->persistFeed();
        $userId = $this->subscribedUser('alice@example.com', $chosen)->requireId();
        $near = $this->persistEntry($chosen, '(g+) near');
        $far = $this->persistEntryAtId($chosen, '(g+) far', MutedTermBackfill::ID_SPAN * 50 + 1);
        $this->persistEntry($far->getFeed(), 'Newest, matching nothing');
        $alice = $this->entityManager->find(User::class, $userId);
        self::assertInstanceOf(User::class, $alice);
        $this->startRestrictedBackfill($alice, '(g+)', $far->getFeed());
        $recorder = $this->queryRecorder();

        $report = $this->backfill->sweep($this->deadlineIn(-1));

        self::assertCount(1, $recorder->queriesMatching('order by e0_.id'));
        self::assertTrue($report->caughtUp);
        self::assertSame([$near->requireId(), $far->requireId()], $this->findMutedEntryIds());
    }

    public function testARestrictedTermResumesAcrossInterleavedFeeds(): void
    {
        $first = $this->persistFeed();
        $second = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $first);
        $this->subscribe($alice, $second);
        $posts = $this->persistCandidatesInTurn(MutedTermBackfill::FEED_BATCH_SIZE + 2, $first, $second);
        $term = $this->startRestrictedBackfill($alice, '(g+)', $first, $second);

        $this->backfill->sweep($this->deadlineIn(-1));

        self::assertCount(MutedTermBackfill::FEED_BATCH_SIZE, $this->findMutedEntryIds());
        $stopped = $this->reloadTerm($term);
        self::assertSame(
            $posts[MutedTermBackfill::FEED_BATCH_SIZE - 1]->requireId(),
            $stopped->getMatchedUpToEntryId(),
        );
        self::assertTrue($stopped->isBackfilling());

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertCount(\count($posts), $this->findMutedEntryIds());
        self::assertFalse($this->reloadTerm($term)->isBackfilling());
    }

    public function testATermOnAsManyFeedsAsABatchWalkTakesReachesAFarPostInOneSlice(): void
    {
        [$alice, $far, $feeds] = $this->persistFarPostAmongFeeds(MutedTermBackfill::FEED_BATCH_MAX_FEEDS);
        $this->startRestrictedBackfill($alice, '(g+)', ...$feeds);

        $report = $this->backfill->sweep($this->deadlineIn(-1));

        self::assertTrue($report->caughtUp);
        self::assertSame([$far->requireId()], $this->findMutedEntryIds());
    }

    public function testATermOnMoreFeedsWalksIdSpansOfItsFeedsOnly(): void
    {
        $unchosen = $this->persistFeed('https://example.com/unchosen.xml');
        $unchosenId = $unchosen->requireId();
        $this->persistEntry($unchosen, '(g+) elsewhere');
        [$alice, $far, $feeds] = $this->persistFarPostAmongFeeds(MutedTermBackfill::FEED_BATCH_MAX_FEEDS + 1);
        $unchosen = $this->entityManager->find(Feed::class, $unchosenId);
        self::assertInstanceOf(Feed::class, $unchosen);
        $this->subscribe($alice, $unchosen);
        $term = $this->startRestrictedBackfill($alice, '(g+)', ...$feeds);

        $this->backfill->sweep($this->deadlineIn(-1));

        self::assertSame(MutedTermBackfill::ID_SPAN, $this->reloadTerm($term)->getMatchedUpToEntryId());

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$far->requireId()], $this->findMutedEntryIds());
    }

    public function testMatchingNowFinishesATermOnMoreFeedsThanABatchWalkTakes(): void
    {
        [$alice, $far, $feeds] = $this->persistFarPostAmongFeeds(MutedTermBackfill::FEED_BATCH_MAX_FEEDS + 1);
        $term = $this->startRestrictedBackfill($alice, '(g+)', ...$feeds);

        $this->backfill->matchChosenFeedsNow($term);

        self::assertFalse($term->isBackfilling());
        self::assertSame([$far->requireId()], $this->findMutedEntryIds());
    }

    public function testASweepDetachesWhatWasManagedBeforeIt(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $this->startBackfill($alice, MutedTermKind::Words, '(g+)');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertFalse($this->entityManager->contains($alice));
    }

    public function testAFullLastBatchStillFinishesARestrictedTerm(): void
    {
        $chosen = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->persistCandidatesInTurn(MutedTermBackfill::FEED_BATCH_SIZE, $chosen);
        $term = $this->startRestrictedBackfill($alice, '(g+)', $chosen);

        $this->backfill->sweep($this->deadlineIn(-1));

        self::assertFalse($this->reloadTerm($term)->isBackfilling());
    }

    public function testAFailedMatchLeavesTheMarkOfATermOnAllFeeds(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $term = $this->startBackfill($alice, MutedTermKind::Words, '(g+)');

        $this->sweepWithFailingInsert();
        $this->entityManager->flush();

        self::assertSame(0, $this->reloadTerm($term)->getMatchedUpToEntryId());
    }

    public function testAFailedMatchLeavesTheMarkOfARestrictedTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $term = $this->startRestrictedBackfill($alice, '(g+)', $feed);

        $this->sweepWithFailingInsert();
        $this->entityManager->flush();

        self::assertSame(0, $this->reloadTerm($term)->getMatchedUpToEntryId());
    }

    public function testAnEntryAboveTheCeilingIsLeftToArrival(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $below = $this->persistEntry($feed, '(g+) old');
        $term = $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $term->startBackfillUpTo($below->requireId());
        $this->entityManager->flush();
        $this->persistEntry($feed, '(g+) newer');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$below->requireId()], $this->findMutedEntryIds());
    }

    public function testATermDeletedBetweenSweepsEndsItsBackfill(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $term = $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $term->startBackfillUpTo(5000);
        $this->entityManager->flush();
        $this->backfill->sweep($this->deadlineIn(-1));
        $this->entityManager->remove($this->reloadTerm($term));
        $this->entityManager->flush();

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame(0, $report->termsSwept);
        self::assertTrue($report->caughtUp);
    }

    public function testNothingToBackfillIsCaughtUp(): void
    {
        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame(0, $report->termsSwept);
        self::assertTrue($report->caughtUp);
    }

    public function testMatchFeedsForUserMutesOnlyTheGivenFeedsWithoutClearingTheUnitOfWork(): void
    {
        $fresh = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $fresh);
        $this->subscribe($alice, $other);
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $inFeed = $this->persistEntry($fresh, '(g+) one');
        $this->persistEntry($other, '(g+) two');

        $muted = $this->backfill->matchFeedsForUser($alice->requireId(), [$fresh->requireId()]);

        self::assertSame(1, $muted);
        self::assertTrue($this->entityManager->contains($alice));
        self::assertSame([$inFeed->requireId()], $this->findMutedEntryIds());
    }

    public function testMatchFeedsForUserGivesAnEntryToTheLowestIdTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $first = $this->persistMutedTerm($alice, MutedTermKind::Words, 'tablet');
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) tablet');

        $this->backfill->matchFeedsForUser($alice->requireId(), [$feed->requireId()]);

        $row = $this->entityManager->getRepository(MutedEntry::class)->findOneBy(['entry' => $entry]);
        self::assertSame($first->requireId(), $row?->getMutedTerm()->requireId());
    }

    public function testMatchFeedsForUserReadsOnlyTheFeedsOwnEntriesOnceForAllTerms(): void
    {
        $fresh = $this->persistFeed();
        $crowded = $this->persistFeed('https://example.com/crowded.xml');
        $alice = $this->subscribedUser('alice@example.com', $fresh);
        $this->subscribe($alice, $crowded);
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $this->persistMutedTerm($alice, MutedTermKind::Words, 'tablet');
        $oldest = $this->persistEntry($fresh, '(g+) oldest');
        for ($count = 0; $count < 3; ++$count) {
            $this->persistEntry($crowded, '(g+) tablet elsewhere');
        }
        $newest = $this->persistEntryAtId($fresh, 'tablet far above', MutedTermBackfill::ID_SPAN * 50 + 1);
        $recorder = $this->queryRecorder();

        $muted = $this->backfill->matchFeedsForUser($alice->requireId(), [$fresh->requireId()]);

        self::assertSame(2, $muted);
        self::assertCount(1, $recorder->queriesMatching('order by e0_.id'), 'one batch reads both terms\' entries');
        self::assertSame([$oldest->requireId(), $newest->requireId()], $this->findMutedEntryIds());
    }

    public function testMatchFeedsForUserWalksAFeedPastAFullBatch(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        for ($count = 0; $count < MutedTermBackfill::FEED_BATCH_SIZE; ++$count) {
            $this->entityManager->persist(new Entry(
                $feed,
                'filler-' . $count,
                null,
                'Filler',
                new \DateTimeImmutable('2026-11-29 09:00:00'),
                new \DateTimeImmutable('2026-11-29 09:00:00'),
            ));
        }
        $last = $this->persistEntry($feed, '(g+) past the batch');

        self::assertSame(1, $this->backfill->matchFeedsForUser($alice->requireId(), [$feed->requireId()]));
        self::assertSame([$last->requireId()], $this->findMutedEntryIds());
    }

    public function testMatchFeedsForUserWithoutTermsReadsNoEntry(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) unmuted');
        $recorder = $this->queryRecorder();

        self::assertSame(0, $this->backfill->matchFeedsForUser($alice->requireId(), [$feed->requireId()]));
        self::assertSame([], $recorder->queriesMatching('FROM entry '));
    }

    public function testMatchFeedsForUserReadsNoEntryOfAFeedNoTermCovers(): void
    {
        $chosen = $this->persistFeed();
        $fresh = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $fresh);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, '(g+)', $chosen);
        $this->persistEntry($fresh, '(g+) one');
        $recorder = $this->queryRecorder();

        self::assertSame(0, $this->backfill->matchFeedsForUser($alice->requireId(), [$fresh->requireId()]));
        self::assertSame([], $recorder->queriesMatching('order by e0_.id'));
    }

    public function testBackfillReadsOnlyTheChosenFeeds(): void
    {
        $chosen = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $other);
        $muted = $this->persistEntry($chosen, '(g+) here');
        $this->persistEntry($other, '(g+) elsewhere');
        $this->startRestrictedBackfill($alice, '(g+)', $chosen);

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$muted->requireId()], $this->findMutedEntryIds());
        self::assertSame(1, $report->candidatesScanned);
    }

    public function testATermWithNoFeedLeftFinishesItsBackfill(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $term = $this->startRestrictedBackfill($alice, '(g+)');

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([], $this->findMutedEntryIds());
        self::assertSame(0, $report->candidatesScanned);
        self::assertFalse($this->reloadTerm($term)->isBackfilling());
    }

    public function testMatchFeedsForUserKeepsARestrictedTermOutOfANewFeed(): void
    {
        $chosen = $this->persistFeed();
        $fresh = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $fresh);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, '(g+)', $chosen);
        $this->persistEntry($fresh, '(g+) one');

        self::assertSame(0, $this->backfill->matchFeedsForUser($alice->requireId(), [$fresh->requireId()]));
    }

    public function testSubscribingAgainShowsWhatARestrictedTermHidBefore(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $bob = $this->subscribedUser('bob@example.com', $feed);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, '(g+)', $feed);
        $this->persistRestrictedTerm($bob, MutedTermKind::Words, '(g+)', $feed);
        $this->matcher->matchArrived([$this->persistEntry($feed, '(g+) x')]);
        $this->subscribeAgain($alice, $feed);

        $this->backfill->matchFeedsForUser($alice->requireId(), [$feed->requireId()]);

        $this->entityManager->clear();
        $mutedFor = array_map(
            static fn (MutedEntry $row): int => $row->getUser()->requireId(),
            $this->entityManager->getRepository(MutedEntry::class)->findAll(),
        );
        self::assertSame([$bob->requireId()], $mutedFor);
    }

    public function testSubscribingAgainLeavesAPostToTheTermOnAllFeeds(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRestrictedTerm($alice, MutedTermKind::Words, '(g+)', $feed);
        $onAllFeeds = $this->persistMutedTerm($alice, MutedTermKind::Words, 'tablet');
        $entry = $this->persistEntry($feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);
        $this->subscribeAgain($alice, $feed);

        $this->backfill->matchFeedsForUser($alice->requireId(), [$feed->requireId()]);

        $row = $this->entityManager->getRepository(MutedEntry::class)->findOneBy(['entry' => $entry]);
        self::assertSame($onAllFeeds->requireId(), $row?->getMutedTerm()->requireId());
    }

    public function testASliceHoldsTheTermWhileItMatches(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $term = $this->startBackfill($alice, MutedTermKind::Words, '(g+)');
        $this->entityManager->clear();
        $probe = new MutedTermLockProbe($this->locks(), $term->requireId());
        $this->entityManager->getEventManager()->addEventListener([Events::postLoad, Events::onFlush], $probe);

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([false], array_unique($probe->freeAtReads()));
        self::assertSame([false], array_unique($probe->freeAtFlushes()));
        self::assertTrue($probe->isFree());
    }

    public function testASweepLeavesATermToAnAnnouncedChangeAndWalksTheOthers(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $ofChangingTerm = $this->persistEntry($feed, '(g+) x');
        $ofOtherTerm = $this->persistEntry($feed, 'tablet');
        $changing = $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $mark = $ofChangingTerm->requireId() - 1;
        $changing->startBackfillUpTo($mark + 3 * MutedTermBackfill::ID_SPAN);
        $changing->advanceMatchedUpTo($mark);
        $other = $this->startBackfill($alice, MutedTermKind::Words, 'tablet');
        $announcement = $this->locks()->createLock(MutedTermLock::buildAnnouncementName($changing->requireId()));
        $announcement->acquire();

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$ofOtherTerm->requireId()], $this->findMutedEntryIds());
        self::assertSame($mark, $this->reloadTerm($changing)->getMatchedUpToEntryId());
        self::assertFalse($this->reloadTerm($other)->isBackfilling());
        self::assertSame(1, $report->termsSwept);
        self::assertFalse($report->caughtUp);

        $announcement->release();
        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$ofChangingTerm->requireId(), $ofOtherTerm->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadTerm($changing)->isBackfilling());
    }

    public function testAChangeBetweenTwoSlicesCountsForBoth(): void
    {
        $dropped = $this->persistFeed();
        $added = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $dropped);
        $addedSubscription = $this->subscribe($alice, $added);
        $this->persistCandidatesInTurn(MutedTermBackfill::FEED_BATCH_SIZE + 1, $dropped);
        $mutedLast = $this->persistEntry($added, '(g+) added');
        $term = $this->startRestrictedBackfill($alice, '(g+)', $dropped);
        $this->backfill->sweep($this->deadlineIn(-1));
        self::assertCount(MutedTermBackfill::FEED_BATCH_SIZE, $this->findMutedEntryIds());
        $stopped = $this->reloadTerm($term);
        self::assertTrue($stopped->isBackfilling());

        $this->editor()->changeFeeds($stopped, new MutedTermFeedsModel(false, [$addedSubscription->requireId()]));
        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$mutedLast->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadTerm($term)->isBackfilling());
    }

    public function testMatchingNowFinishesARestrictedTermAndKeepsTheUnitOfWork(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $post = $this->persistEntry($feed, '(g+) x');
        $term = $this->startRestrictedBackfill($alice, '(g+)', $feed);

        $this->backfill->matchChosenFeedsNow($term);

        self::assertFalse($term->isBackfilling());
        self::assertTrue($this->entityManager->contains($term));
        self::assertTrue($this->entityManager->contains($alice));
        self::assertSame([$post->requireId()], $this->findMutedEntryIds());
    }

    public function testMatchingNowLeavesATermOnAllFeedsToTheSweep(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $term = $this->startBackfill($alice, MutedTermKind::Words, '(g+)');

        $this->backfill->matchChosenFeedsNow($term);

        self::assertTrue($term->isBackfilling());
        self::assertSame([], $this->findMutedEntryIds());
    }

    public function testMatchingNowStopsAtItsTimeLimit(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(MutedTermBackfill::FEED_BATCH_SIZE + 1, $feed);
        $term = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $this->passTimeAtEveryFlush(MutedTermBackfill::SAVE_SECONDS);

        $this->backfill->matchChosenFeedsNow($term);

        self::assertTrue($term->isBackfilling());
        self::assertCount(MutedTermBackfill::FEED_BATCH_SIZE, $this->findMutedEntryIds());

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertCount(MutedTermBackfill::FEED_BATCH_SIZE + 1, $this->findMutedEntryIds());
    }

    public function testMatchingNowRunsAnotherSliceWithinItsTimeLimit(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(MutedTermBackfill::FEED_BATCH_SIZE + 1, $feed);
        $term = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $this->passTimeAtEveryFlush(MutedTermBackfill::SAVE_SECONDS - 1);

        $this->backfill->matchChosenFeedsNow($term);

        self::assertFalse($term->isBackfilling());
        self::assertCount(MutedTermBackfill::FEED_BATCH_SIZE + 1, $this->findMutedEntryIds());
    }

    public function testMatchingNowGivesWayToARunningSlice(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $term = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $running = $this->locks()->createLock(MutedTermLock::buildName($term->requireId()));
        self::assertTrue($running->acquire());

        $this->backfill->matchChosenFeedsNow($term);

        self::assertTrue($term->isBackfilling());
        self::assertSame([], $this->findMutedEntryIds());
        $running->release();
    }

    public function testATermDeletedBetweenTwoSlicesEndsTheWalk(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(MutedTermBackfill::FEED_BATCH_SIZE + 1, $feed);
        $term = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $this->runAfterTheNextFlush(
            fn (Connection $connection) => $connection->delete('muted_term', ['id' => $term->requireId()]),
        );

        $this->backfill->matchChosenFeedsNow($term);

        self::assertTrue($term->isBackfilling(), 'no slice walks the deleted term to its ceiling');
    }

    public function testASliceReadsTheMarkStoredSinceTheLastOne(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(MutedTermBackfill::FEED_BATCH_SIZE + 1, $feed);
        $term = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $this->runAfterTheNextFlush(fn (Connection $connection) => $connection->executeStatement(
            'UPDATE muted_term SET matched_up_to_entry_id = backfill_ceiling_entry_id WHERE id = :id',
            ['id' => $term->requireId()],
        ));

        $this->backfill->matchChosenFeedsNow($term);

        self::assertCount(MutedTermBackfill::FEED_BATCH_SIZE, $this->findMutedEntryIds());
    }

    private function passTimeAtEveryFlush(int $seconds): void
    {
        $listener = new class ($this->clock, $seconds) {
            public function __construct(private readonly MockClock $clock, private readonly int $seconds)
            {
            }

            public function onFlush(): void
            {
                $this->clock->sleep($this->seconds);
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);
    }

    /** @param \Closure(Connection): mixed $work what another process stores between two slices */
    private function runAfterTheNextFlush(\Closure $work): void
    {
        $listener = new class ($this->entityManager->getConnection(), $work) {
            private bool $hasRun = false;

            public function __construct(private readonly Connection $connection, private readonly \Closure $work)
            {
            }

            public function postFlush(): void
            {
                if ($this->hasRun) {
                    return;
                }
                $this->hasRun = true;
                ($this->work)($this->connection);
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::postFlush, $listener);
    }

    private function sweepWithFailingInsert(): void
    {
        $this->queryRecorder()->failQueriesMatching('INTO muted_entry');

        try {
            $this->backfill->sweep($this->deadlineIn(60));
            self::fail('The match did not fail.');
        } catch (SimulatedFailure) {
        }
    }

    private function editor(): MutedTermEditor
    {
        $editor = self::getContainer()->get(MutedTermEditor::class);
        self::assertInstanceOf(MutedTermEditor::class, $editor);

        return $editor;
    }

    private function locks(): LockFactory
    {
        $locks = self::getContainer()->get(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $locks);

        return $locks;
    }

    private function queryRecorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }

    private function startRestrictedBackfill(User $user, string $term, Feed ...$feeds): MutedTerm
    {
        $mutedTerm = $this->persistRestrictedTerm($user, MutedTermKind::Words, $term, ...$feeds);
        $mutedTerm->startBackfillUpTo(
            (new MutedTermCandidateRepository($this->entityManager))->findNewestEntryId(),
        );
        $this->entityManager->flush();

        return $mutedTerm;
    }

    /** @return array{User, Entry, list<Feed>} a user who follows the feeds, the far post being in the first */
    private function persistFarPostAmongFeeds(int $feedCount): array
    {
        $far = $this->persistEntryAtId($this->persistFeed(), '(g+) far', MutedTermBackfill::ID_SPAN * 50 + 1);
        $feeds = [$far->getFeed()];
        while (\count($feeds) < $feedCount) {
            $feeds[] = $this->persistFeed(sprintf('https://example.com/%d.xml', \count($feeds)));
        }
        $alice = $this->user('alice@example.com');
        foreach ($feeds as $feed) {
            $this->subscribe($alice, $feed);
        }

        return [$alice, $far, $feeds];
    }

    /** @return list<Entry> lowest id first, taking the feeds in turn */
    private function persistCandidatesInTurn(int $count, Feed ...$feeds): array
    {
        $published = new \DateTimeImmutable('2026-11-29 09:00:00');
        $entries = [];
        for ($index = 0; $index < $count; ++$index) {
            $feed = $feeds[$index % \count($feeds)];
            $entry = new Entry($feed, 'candidate-' . $index, null, '(g+) candidate', $published, $published);
            $this->entityManager->persist($entry);
            $entries[] = $entry;
        }
        $this->entityManager->flush();

        return $entries;
    }

    private function persistEntryAtId(Feed $feed, string $title, int $id): Entry
    {
        $entry = $this->persistEntry($feed, $title);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry SET id = :moved WHERE id = :persisted',
            ['moved' => $id, 'persisted' => $entry->requireId()],
        );
        $this->entityManager->clear();
        $moved = $this->entityManager->find(Entry::class, $id);
        self::assertInstanceOf(Entry::class, $moved);

        return $moved;
    }

    private function startBackfill(User $user, MutedTermKind $kind, string $term): MutedTerm
    {
        $mutedTerm = $this->persistMutedTerm($user, $kind, $term);
        $mutedTerm->startBackfillUpTo(
            (new MutedTermCandidateRepository($this->entityManager))->findNewestEntryId(),
        );
        $this->entityManager->flush();

        return $mutedTerm;
    }

    private function deadlineIn(int $seconds): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->modify(sprintf('%+d seconds', $seconds));
    }

    private function reloadTerm(MutedTerm $term): MutedTerm
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(MutedTerm::class, $term->requireId());
        self::assertInstanceOf(MutedTerm::class, $reloaded);

        return $reloaded;
    }

    private function subscribedUser(string $email, Feed $feed): User
    {
        $user = $this->user($email);
        $this->subscribe($user, $feed);

        return $user;
    }

    private function subscribeAgain(User $user, Feed $feed): void
    {
        $subscription = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $user, 'feed' => $feed]);
        self::assertNotNull($subscription);
        $this->entityManager->remove($subscription);
        $this->entityManager->flush();
        $this->subscribe($user, $feed);
    }

    /** @return list<int> */
    private function findMutedEntryIds(): array
    {
        $this->entityManager->clear();
        $ids = array_map(
            static fn (MutedEntry $row): int => $row->getEntry()->requireId(),
            $this->entityManager->getRepository(MutedEntry::class)->findAll(),
        );
        sort($ids);

        return $ids;
    }
}
