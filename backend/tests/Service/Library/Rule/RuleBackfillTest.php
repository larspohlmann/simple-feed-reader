<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule;

use App\Entity\Entry;
use App\Entity\EntryText;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleFeedsModel;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\Rule\RuleLock;
use App\Service\Library\Rule\RuleMatcher;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\RuleLockProbe;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SimulatedFailure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;

final class RuleBackfillTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use SeedsUsers;

    private const int FAR_ID_GAP = 6000;

    private RuleBackfill $backfill;
    private RuleMatcher $matcher;
    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new MockClock('2026-11-29 12:00:00');
        $this->matcher = ArrivedEntriesWiring::buildMatcher($this->entityManager, $this->clock);
        $rules = $this->entityManager->getRepository(Rule::class);
        self::assertInstanceOf(RuleRepository::class, $rules);
        $this->backfill = new RuleBackfill(
            $rules,
            new RuleCandidateRepository($this->entityManager),
            $this->matcher,
            ArrivedEntriesWiring::buildRuleActions($this->entityManager, $this->clock),
            new RuleLock($this->locks()),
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
        $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$muted->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
        self::assertTrue($report->caughtUp);
        self::assertSame(1, $report->rulesSwept);
        self::assertSame(1, $report->candidatesScanned);
        self::assertSame(1, $report->resultsStored);
    }

    public function testABackfillMutesOlderEntriesByCategory(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $tagged = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($tagged, 'Sponsored');
        $this->persistEntry($feed, 'Sponsored');
        $this->startBackfill($alice, RuleConditionKind::Category, 'sponsor*');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$tagged->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillSkipsEntriesOfFeedsTheUserDoesNotFollow(): void
    {
        $followed = $this->persistFeed();
        $stranger = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $followed);
        $this->persistEntry($stranger, '(g+) elsewhere');
        $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([], $this->findMutedEntryIds());
    }

    public function testBackfillMutesATitleWhoseCaseDiffersOutsideAscii(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Über alles');
        $this->startBackfill($alice, RuleConditionKind::Words, 'über');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$entry->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillMutesATitleWithARunOfSpacesTheTermCollapses(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Elon  Musk buys');
        $this->startBackfill($alice, RuleConditionKind::Words, 'Elon Musk');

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
        $this->startBackfill($alice, RuleConditionKind::Title, 'weekly roundup');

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
        $this->startBackfill($alice, RuleConditionKind::Words, '100%_off!');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$literal->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillMutesAWildcardRuleAndKeepsItsLiteralWordEdge(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Bitcoin fällt');
        $this->persistEntry($feed, 'Coinbase news');
        $this->startBackfill($alice, RuleConditionKind::Words, '*coin');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$entry->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillStillMutesARuleWithoutAPrefilterFragment(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $entry = $this->persistEntry($feed, 'Is a b here');
        $this->persistEntry($feed, 'Is ab here');
        $this->startBackfill($alice, RuleConditionKind::Words, 'a b');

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
        $this->startBackfill($alice, RuleConditionKind::Words, 'bayern');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([], $this->findMutedEntryIds());
        self::assertSame([$entry->requireId()], array_column($this->matcher->matchArrived([$entry]), 'entryId'));
    }

    public function testBackfillMutesAnAccountOnANetworkFeedOnly(): void
    {
        $network = $this->persistFeed(NetworkFeedSubscriptions::MASTODON_PROFILE);
        $plain = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $network);
        $this->subscribe($alice, $plain);
        $post = $this->persistEntry($network, 'Hello', 'https://mastodon.social/@troll');
        $this->persistEntry($plain, 'Hello', 'https://mastodon.social/@troll');
        $this->startBackfill($alice, RuleConditionKind::Account, '@troll');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$post->requireId()], $this->findMutedEntryIds());
    }

    public function testBackfillStopsAtTheDeadlineAndResumesFromItsMark(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $posts = $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $feed);
        $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

        $stopped = $this->backfill->sweep($this->deadlineIn(-1));

        self::assertSame(
            $posts[RuleBackfill::BATCH_SIZE - 1]->requireId(),
            $this->reloadRule($rule)->getMatchedUpToEntryId(),
        );
        self::assertFalse($stopped->caughtUp);
        self::assertSame(1, $stopped->rulesSwept);

        $resumed = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame($rule->getBackfillCeilingEntryId(), $this->reloadRule($rule)->getMatchedUpToEntryId());
        self::assertTrue($resumed->caughtUp);
    }

    public function testARuleOnAllFeedsReachesAFarPostInOneSlice(): void
    {
        $far = $this->persistFarEntry($this->persistFeed(), '(g+) far');
        $alice = $this->subscribedUser('alice@example.com', $far->getFeed());
        $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

        $report = $this->backfill->sweep($this->deadlineIn(-1));

        self::assertTrue($report->caughtUp);
        self::assertSame([$far->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    public function testASliceEndsAtTheLastEntryOfItsSpan(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $gapBeforeTheSpan = $this->persistEntry($feed, 'quiet');
        $entries = $this->persistQuietEntries(RuleBackfill::ENTRY_SPAN + 1, $feed);
        $this->entityManager->remove($gapBeforeTheSpan);
        $this->entityManager->flush();
        $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

        $stopped = $this->backfill->sweep($this->deadlineIn(-1));

        self::assertSame(
            $entries[RuleBackfill::ENTRY_SPAN - 1]->requireId(),
            $this->reloadRule($rule)->getMatchedUpToEntryId(),
        );
        self::assertFalse($stopped->caughtUp);
        self::assertTrue($this->backfill->sweep($this->deadlineIn(60))->caughtUp);
    }

    public function testARangeWithMoreThanABatchOfCandidatesLosesNone(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $posts = $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $feed);
        $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');
        $rule->advanceMatchedUpTo($posts[0]->requireId() - 1);
        $this->entityManager->flush();

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertTrue($report->caughtUp);
        self::assertCount(\count($posts), $this->findMutedEntryIds());
    }

    public function testARestrictedRuleReachesAFarPostInOneSlice(): void
    {
        $chosen = $this->persistFeed();
        $userId = $this->subscribedUser('alice@example.com', $chosen)->requireId();
        $near = $this->persistEntry($chosen, '(g+) near');
        $far = $this->persistFarEntry($chosen, '(g+) far');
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

    public function testARestrictedRuleResumesAcrossInterleavedFeeds(): void
    {
        $first = $this->persistFeed();
        $second = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $first);
        $this->subscribe($alice, $second);
        $posts = $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 2, $first, $second);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $first, $second);

        $this->backfill->sweep($this->deadlineIn(-1));

        self::assertCount(RuleBackfill::BATCH_SIZE, $this->findMutedEntryIds());
        $stopped = $this->reloadRule($rule);
        self::assertSame(
            $posts[RuleBackfill::BATCH_SIZE - 1]->requireId(),
            $stopped->getMatchedUpToEntryId(),
        );
        self::assertTrue($stopped->isBackfilling());

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertCount(\count($posts), $this->findMutedEntryIds());
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    public function testARuleOnTheMostFeedsOfAWholeRangeReachesAFarPostInOneSlice(): void
    {
        [$alice, $far, $feeds] = $this->persistFarPostAmongFeeds(RuleBackfill::WHOLE_RANGE_MAX_FEEDS);
        $this->startRestrictedBackfill($alice, '(g+)', ...$feeds);

        $report = $this->backfill->sweep($this->deadlineIn(-1));

        self::assertTrue($report->caughtUp);
        self::assertSame([$far->requireId()], $this->findMutedEntryIds());
    }

    public function testARuleOnMoreFeedsReadsItsFeedsOnly(): void
    {
        $unchosen = $this->persistFeed('https://example.com/unchosen.xml');
        $unchosenId = $unchosen->requireId();
        $this->persistEntry($unchosen, '(g+) elsewhere');
        [$alice, $far, $feeds] = $this->persistFarPostAmongFeeds(RuleBackfill::WHOLE_RANGE_MAX_FEEDS + 1);
        $unchosen = $this->entityManager->find(Feed::class, $unchosenId);
        self::assertInstanceOf(Feed::class, $unchosen);
        $this->subscribe($alice, $unchosen);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', ...$feeds);

        $this->backfill->sweep($this->deadlineIn(-1));

        self::assertSame([$far->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    public function testARuleOnMoreFeedsStopsAtTheLastEntryOfItsSpan(): void
    {
        $alice = $this->user('alice@example.com');
        $feeds = [];
        while (\count($feeds) <= RuleBackfill::WHOLE_RANGE_MAX_FEEDS) {
            $feeds[] = $feed = $this->persistFeed(sprintf('https://example.com/%d.xml', \count($feeds)));
            $this->subscribe($alice, $feed);
        }
        $entries = $this->persistQuietEntries(RuleBackfill::ENTRY_SPAN + 1, ...$feeds);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', ...$feeds);

        $this->backfill->sweep($this->deadlineIn(-1));

        self::assertSame(
            $entries[RuleBackfill::ENTRY_SPAN - 1]->requireId(),
            $this->reloadRule($rule)->getMatchedUpToEntryId(),
        );
    }

    public function testASpanThatReachesPastTheCeilingEndsThere(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $atCeiling = $this->persistEntry($feed, '(g+) old');
        $this->persistEntry($feed, '(g+) newer');
        $this->persistQuietEntries(RuleBackfill::ENTRY_SPAN, $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $rule->startBackfill();
        $rule->fixBackfillCeiling($atCeiling->requireId());
        $this->entityManager->flush();

        $this->backfill->sweep($this->deadlineIn(-1));

        self::assertSame($atCeiling->requireId(), $this->reloadRule($rule)->getMatchedUpToEntryId());
        self::assertSame([$atCeiling->requireId()], $this->findMutedEntryIds());
    }

    public function testMatchingNowFinishesARuleThatWalksEntrySpans(): void
    {
        [$alice, $far, $feeds] = $this->persistFarPostAmongFeeds(RuleBackfill::WHOLE_RANGE_MAX_FEEDS + 1);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', ...$feeds);

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertFalse($rule->isBackfilling());
        self::assertSame([$far->requireId()], $this->findMutedEntryIds());
    }

    public function testASweepDetachesWhatWasManagedBeforeIt(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertFalse($this->entityManager->contains($alice));
    }

    public function testAFullLastBatchStillFinishesARestrictedRule(): void
    {
        $chosen = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE, $chosen);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $chosen);

        $this->backfill->sweep($this->deadlineIn(-1));

        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    public function testAFailedMatchLeavesTheMark(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $feed);

        $this->sweepWithFailingInsert();
        $this->entityManager->flush();

        self::assertSame(0, $this->reloadRule($rule)->getMatchedUpToEntryId());
    }

    public function testAnEntryAboveTheCeilingIsLeftToArrival(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $below = $this->persistEntry($feed, '(g+) old');
        $rule = $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $rule->startBackfill();
        $rule->fixBackfillCeiling($below->requireId());
        $this->entityManager->flush();
        $this->persistEntry($feed, '(g+) newer');

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$below->requireId()], $this->findMutedEntryIds());
    }

    /** @param \Closure(self, User, Subscription, Subscription): Rule $write mutes '(g+)' in the second feed from now */
    #[DataProvider('writesThatStartAPass')]
    public function testAPostStoredBetweenTheWriteAndTheFirstSliceIsMatchedOnce(\Closure $write): void
    {
        $feed = $this->persistFeed('https://example.com/second.xml');
        $alice = $this->user('alice@example.com');
        $first = $this->subscribe($alice, $this->persistFeed());
        $rule = $write($this, $alice, $first, $this->subscribe($alice, $feed));
        $unmatched = $this->persistEntry($feed, '(g+) its arrival read the rules before the write');
        $matched = $this->persistEntry($feed, '(g+) its arrival read the new rule');
        $this->matcher->matchArrived([$matched]);

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$unmatched->requireId(), $matched->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    /** @return iterable<string, array{\Closure(self, User, Subscription, Subscription): Rule}> */
    public static function writesThatStartAPass(): iterable
    {
        $toMute = static fn (string $term): RuleDefinitionModel
            => new RuleDefinitionModel(new RuleConditionModel(RuleConditionKind::Words, $term), RuleAction::Mute);
        yield 'a new rule' => [
            static fn (self $test, User $user): Rule
                => $test->editor()->add($user, $toMute('(g+)'), new RuleFeedsModel(true, [])),
        ];
        yield 'a changed definition' => [
            static function (self $test, User $user) use ($toMute): Rule {
                $rule = $test->persistRule($user, RuleConditionKind::Words, 'tablet');
                $test->editor()->change($rule, $toMute('(g+)'), new RuleFeedsModel(true, []));

                return $rule;
            },
        ];
        yield 'an added feed' => [
            static function (self $test, User $user, Subscription $first, Subscription $second) use ($toMute): Rule {
                $rule = $test->persistRestrictedRule($user, RuleConditionKind::Words, '(g+)', $first->getFeed());
                $chosenIds = [$first->requireId(), $second->requireId()];
                $test->editor()->change($rule, $toMute('(g+)'), new RuleFeedsModel(false, $chosenIds));

                return $rule;
            },
        ];
    }

    public function testASliceThatBreaksOffGoesOnBelowTheSameCeiling(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $below = $this->persistEntry($feed, '(g+) old');
        $rule = $this->startOpenBackfill(
            $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $feed),
        );
        $this->breakOffTheSweepBefore('INTO muted_entry');
        $stopped = $this->reloadRule($rule);
        self::assertSame(0, $stopped->getMatchedUpToEntryId());
        self::assertSame($below->requireId(), $stopped->getBackfillCeilingEntryId());
        $this->persistEntry($this->findManaged($feed), '(g+) newer');
        $recorder = $this->queryRecorder();

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([], $recorder->queriesMatching('MAX('));
        self::assertSame([$below->requireId()], $this->findMutedEntryIds());
    }

    public function testAPassBrokenOffBeforeItsCeilingWasReadStartsOver(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $post = $this->persistEntry($feed, '(g+) x');
        $rule = $this->startOpenBackfill($this->persistRule($alice, RuleConditionKind::Words, '(g+)'));

        $this->breakOffTheSweepBefore('MAX(');
        self::assertTrue($this->reloadRule($rule)->hasOpenBackfillCeiling());
        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$post->requireId()], $this->findMutedEntryIds());
    }

    public function testAChangeDuringAPassStartsOverBelowANewCeiling(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $feed);
        $rule = $this->startOpenBackfill(
            $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $feed),
        );
        $this->backfill->sweep($this->deadlineIn(-1));
        $stopped = $this->reloadRule($rule);
        self::assertTrue($stopped->isBackfilling());
        self::assertFalse($stopped->hasOpenBackfillCeiling());
        $newest = $this->persistEntry($this->findManaged($feed), 'phone');

        $this->editor()->change(
            $stopped,
            new RuleDefinitionModel(new RuleConditionModel(RuleConditionKind::Words, 'phone'), RuleAction::Mute),
            new RuleFeedsModel(true, []),
        );
        $restarted = $this->reloadRule($rule);
        self::assertSame(0, $restarted->getMatchedUpToEntryId());
        self::assertTrue($restarted->hasOpenBackfillCeiling());
        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$newest->requireId()], $this->findMutedEntryIds());
        self::assertSame($newest->requireId(), $this->reloadRule($rule)->getBackfillCeilingEntryId());
    }

    public function testAPassWithoutAnyPostEndsWithTheNextSweep(): void
    {
        $rule = $this->startOpenBackfill(
            $this->persistRule($this->user('alice@example.com'), RuleConditionKind::Words, '(g+)'),
        );
        self::assertTrue($rule->isBackfilling());

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertTrue($report->caughtUp);
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    public function testMatchingNowReadsTheCeilingItself(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $rule = $this->startOpenBackfill(
            $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $feed),
        );
        $post = $this->persistEntry($feed, '(g+) x');

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertFalse($rule->isBackfilling());
        self::assertSame($post->requireId(), $rule->getBackfillCeilingEntryId());
        self::assertSame([$post->requireId()], $this->findMutedEntryIds());
    }

    public function testARuleDeletedBetweenSweepsEndsItsBackfill(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $feed);
        $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');
        $this->backfill->sweep($this->deadlineIn(-1));
        $stopped = $this->reloadRule($rule);
        self::assertTrue($stopped->isBackfilling());
        $this->entityManager->remove($stopped);
        $this->entityManager->flush();

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame(0, $report->rulesSwept);
        self::assertTrue($report->caughtUp);
    }

    public function testNothingToBackfillIsCaughtUp(): void
    {
        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame(0, $report->rulesSwept);
        self::assertTrue($report->caughtUp);
    }

    public function testMatchFeedsForUserMutesOnlyTheGivenFeedsWithoutClearingTheUnitOfWork(): void
    {
        $fresh = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $fresh);
        $this->subscribe($alice, $other);
        $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $inFeed = $this->persistEntry($fresh, '(g+) one');
        $this->persistEntry($other, '(g+) two');

        $muted = $this->backfill->matchFeedsForUser($alice->requireId(), [$fresh->requireId()]);

        self::assertSame(1, $muted);
        self::assertTrue($this->entityManager->contains($alice));
        self::assertSame([$inFeed->requireId()], $this->findMutedEntryIds());
    }

    public function testMatchFeedsForUserGivesAnEntryToTheLowestIdRule(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $first = $this->persistRule($alice, RuleConditionKind::Words, 'tablet');
        $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) tablet');

        $this->backfill->matchFeedsForUser($alice->requireId(), [$feed->requireId()]);

        $row = $this->entityManager->getRepository(MutedEntry::class)->findOneBy(['entry' => $entry]);
        self::assertSame($first->requireId(), $row?->getRule()->requireId());
    }

    public function testMatchFeedsForUserReadsOnlyTheFeedsOwnEntriesOnceForAllRules(): void
    {
        $fresh = $this->persistFeed();
        $crowded = $this->persistFeed('https://example.com/crowded.xml');
        $alice = $this->subscribedUser('alice@example.com', $fresh);
        $this->subscribe($alice, $crowded);
        $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $this->persistRule($alice, RuleConditionKind::Words, 'tablet');
        $oldest = $this->persistEntry($fresh, '(g+) oldest');
        for ($count = 0; $count < 3; ++$count) {
            $this->persistEntry($crowded, '(g+) tablet elsewhere');
        }
        $newest = $this->persistFarEntry($fresh, 'tablet far above');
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
        $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        for ($count = 0; $count < RuleBackfill::BATCH_SIZE; ++$count) {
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

    public function testMatchFeedsForUserWithoutRulesReadsNoEntry(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) unmuted');
        $recorder = $this->queryRecorder();

        self::assertSame(0, $this->backfill->matchFeedsForUser($alice->requireId(), [$feed->requireId()]));
        self::assertSame([], $recorder->queriesMatching('FROM entry '));
    }

    public function testMatchFeedsForUserReadsNoEntryOfAFeedNoRuleCovers(): void
    {
        $chosen = $this->persistFeed();
        $fresh = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $fresh);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $chosen);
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

    public function testARuleWithNoFeedLeftFinishesItsBackfill(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $rule = $this->startRestrictedBackfill($alice, '(g+)');

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([], $this->findMutedEntryIds());
        self::assertSame(0, $report->candidatesScanned);
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    public function testMatchFeedsForUserKeepsARestrictedRuleOutOfANewFeed(): void
    {
        $chosen = $this->persistFeed();
        $fresh = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $fresh);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $chosen);
        $this->persistEntry($fresh, '(g+) one');

        self::assertSame(0, $this->backfill->matchFeedsForUser($alice->requireId(), [$fresh->requireId()]));
    }

    public function testSubscribingAgainShowsWhatARestrictedRuleHidBefore(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $bob = $this->subscribedUser('bob@example.com', $feed);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $feed);
        $this->persistRestrictedRule($bob, RuleConditionKind::Words, '(g+)', $feed);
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

    public function testSubscribingAgainLeavesAPostToTheRuleOnAllFeeds(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $feed);
        $onAllFeeds = $this->persistRule($alice, RuleConditionKind::Words, 'tablet');
        $entry = $this->persistEntry($feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);
        $this->subscribeAgain($alice, $feed);

        $this->backfill->matchFeedsForUser($alice->requireId(), [$feed->requireId()]);

        $row = $this->entityManager->getRepository(MutedEntry::class)->findOneBy(['entry' => $entry]);
        self::assertSame($onAllFeeds->requireId(), $row?->getRule()->requireId());
    }

    public function testASliceHoldsTheRuleWhileItMatches(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');
        $this->entityManager->clear();
        $probe = new RuleLockProbe($this->locks(), $rule->requireId());
        $this->entityManager->getEventManager()->addEventListener([Events::postLoad, Events::onFlush], $probe);

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([false], array_unique($probe->freeAtReads()));
        self::assertSame([false], array_unique($probe->freeAtFlushes()));
        self::assertTrue($probe->isFree());
    }

    public function testASweepLeavesARuleToAnAnnouncedChangeAndWalksTheOthers(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $ofChangingRule = $this->persistEntry($feed, '(g+) x');
        $ofOtherRule = $this->persistEntry($feed, 'tablet');
        $changing = $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $mark = $ofChangingRule->requireId() - 1;
        $changing->startBackfill();
        $changing->fixBackfillCeiling($mark + self::FAR_ID_GAP);
        $changing->advanceMatchedUpTo($mark);
        $other = $this->startBackfill($alice, RuleConditionKind::Words, 'tablet');
        $announcement = $this->locks()->createLock(RuleLock::buildAnnouncementName($changing->requireId()));
        $announcement->acquire();

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$ofOtherRule->requireId()], $this->findMutedEntryIds());
        self::assertSame($mark, $this->reloadRule($changing)->getMatchedUpToEntryId());
        self::assertFalse($this->reloadRule($other)->isBackfilling());
        self::assertSame(1, $report->rulesSwept);
        self::assertFalse($report->caughtUp);

        $announcement->release();
        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$ofChangingRule->requireId(), $ofOtherRule->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadRule($changing)->isBackfilling());
    }

    public function testAChangeBetweenTwoSlicesCountsForBoth(): void
    {
        $dropped = $this->persistFeed();
        $added = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $dropped);
        $addedSubscription = $this->subscribe($alice, $added);
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $dropped);
        $mutedLast = $this->persistEntry($added, '(g+) added');
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $dropped);
        $this->backfill->sweep($this->deadlineIn(-1));
        self::assertCount(RuleBackfill::BATCH_SIZE, $this->findMutedEntryIds());
        $stopped = $this->reloadRule($rule);
        self::assertTrue($stopped->isBackfilling());

        $this->editor()->change(
            $stopped,
            RuleDefinitionModel::fromRule($stopped),
            new RuleFeedsModel(false, [$addedSubscription->requireId()]),
        );
        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame([$mutedLast->requireId()], $this->findMutedEntryIds());
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    public function testMatchingNowFinishesARestrictedRuleAndKeepsTheUnitOfWork(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $post = $this->persistEntry($feed, '(g+) x');
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $feed);

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertFalse($rule->isBackfilling());
        self::assertTrue($this->entityManager->contains($rule));
        self::assertTrue($this->entityManager->contains($alice));
        self::assertSame([$post->requireId()], $this->findMutedEntryIds());
    }

    public function testMatchingNowLeavesARuleOnAllFeedsToTheSweep(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertTrue($rule->isBackfilling());
        self::assertSame([], $this->findMutedEntryIds());
    }

    public function testMatchingNowStopsAtItsTimeLimit(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $feed);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $this->runAfterTheNextFlush(fn () => $this->clock->sleep(RuleBackfill::SAVE_SECONDS));

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertTrue($rule->isBackfilling());
        self::assertCount(RuleBackfill::BATCH_SIZE, $this->findMutedEntryIds());

        $this->backfill->sweep($this->deadlineIn(60));

        self::assertCount(RuleBackfill::BATCH_SIZE + 1, $this->findMutedEntryIds());
    }

    public function testMatchingNowRunsAnotherSliceWithinItsTimeLimit(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $feed);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $this->runAfterTheNextFlush(fn () => $this->clock->sleep(RuleBackfill::SAVE_SECONDS - 1));

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertFalse($rule->isBackfilling());
        self::assertCount(RuleBackfill::BATCH_SIZE + 1, $this->findMutedEntryIds());
    }

    public function testMatchingNowGivesWayToARunningSlice(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistEntry($feed, '(g+) x');
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $running = $this->locks()->createLock(RuleLock::buildName($rule->requireId()));
        self::assertTrue($running->acquire());

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertTrue($rule->isBackfilling());
        self::assertSame([], $this->findMutedEntryIds());
        $running->release();
    }

    public function testARuleDeletedBetweenTwoSlicesEndsTheWalk(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $feed);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $this->runAfterTheNextFlush(
            fn (Connection $connection) => $connection->delete('rule', ['id' => $rule->requireId()]),
        );

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertTrue($rule->isBackfilling(), 'no slice walks the deleted term to its ceiling');
    }

    public function testASliceReadsTheMarkStoredSinceTheLastOne(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE + 1, $feed);
        $rule = $this->startRestrictedBackfill($alice, '(g+)', $feed);
        $this->runAfterTheNextFlush(fn (Connection $connection) => $connection->executeStatement(
            'UPDATE rule SET matched_up_to_entry_id = backfill_ceiling_entry_id WHERE id = :id',
            ['id' => $rule->requireId()],
        ));

        $this->backfill->matchChosenFeedsNow($rule);

        self::assertCount(RuleBackfill::BATCH_SIZE, $this->findMutedEntryIds());
    }

    public function testATermCorrectedDuringTheWalkLeavesOnlyTheNewTermsLabels(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $label = $this->labelNamed($alice, 'Work');
        $early = $this->persistEntry($feed, 'Tablet and phone');
        $this->persistCandidatesInTurn(RuleBackfill::BATCH_SIZE, $feed);
        $late = $this->persistEntry($feed, 'Phone');
        $rule = $this->persistLabelingRule($label, '(g+)');
        $rule->startBackfill();
        $rule->fixBackfillCeiling($late->requireId());
        $rule->advanceMatchedUpTo($early->requireId() - 1);
        $this->entityManager->flush();
        $this->backfill->sweep($this->deadlineIn(-1));
        self::assertNotSame([], $this->findLabelRows($label));
        $stopped = $this->reloadRule($rule);
        self::assertTrue($stopped->isBackfilling());

        $this->editor()->change(
            $stopped,
            new RuleDefinitionModel(
                new RuleConditionModel(RuleConditionKind::Words, 'phone'),
                RuleAction::Label,
                $label->requireId(),
            ),
            new RuleFeedsModel(true, []),
        );
        self::assertSame([], $this->findLabelRows($label));
        $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame(
            [[$early->requireId(), $rule->requireId()], [$late->requireId(), $rule->requireId()]],
            $this->findLabelRows($label),
        );
        self::assertFalse($this->reloadRule($rule)->isBackfilling());
    }

    public function testALabelDeletedWhileASliceSetsItEndsThePass(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $label = $this->labelNamed($alice, 'Work');
        $newest = $this->persistEntry($feed, 'tablet');
        $rule = $this->persistLabelingRule($label, 'tablet');
        $rule->startBackfill();
        $rule->fixBackfillCeiling($newest->requireId());
        $this->entityManager->flush();
        $this->queryRecorder()->interruptBefore(
            'INTO entry_label_rule (',
            function () use ($label): void {
                $this->entityManager->getConnection()->delete('label', ['id' => $label->requireId()]);
            },
        );

        $report = $this->backfill->sweep($this->deadlineIn(60));

        self::assertSame(0, $report->resultsStored);
        self::assertTrue($report->caughtUp);
        self::assertSame([], $this->entityManager->getRepository(Rule::class)->findAll());
        self::assertSame([], $this->findLabelRows($label));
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

    private function breakOffTheSweepBefore(string $statement): void
    {
        $this->queryRecorder()->interruptBefore(
            $statement,
            static fn () => throw new SimulatedFailure('The sweep breaks off.'),
        );

        try {
            $this->backfill->sweep($this->deadlineIn(60));
            self::fail('The sweep did not break off.');
        } catch (SimulatedFailure) {
        }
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

    private function editor(): RuleEditor
    {
        $editor = self::getContainer()->get(RuleEditor::class);
        self::assertInstanceOf(RuleEditor::class, $editor);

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

    private function startRestrictedBackfill(User $user, string $rule, Feed ...$feeds): Rule
    {
        return $this->startBackfillOf(
            $this->persistRestrictedRule($user, RuleConditionKind::Words, $rule, ...$feeds),
        );
    }

    /** @return array{User, Entry, list<Feed>} a user who follows the feeds, the far post being in the first */
    private function persistFarPostAmongFeeds(int $feedCount): array
    {
        $far = $this->persistFarEntry($this->persistFeed(), '(g+) far');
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

    /** @return list<Entry> lowest id first, taking the feeds in turn, none matching '(g+)' */
    private function persistQuietEntries(int $count, Feed ...$feeds): array
    {
        $published = new \DateTimeImmutable('2026-11-29 09:00:00');
        $entries = [];
        for ($index = 0; $index < $count; ++$index) {
            $feed = $feeds[$index % \count($feeds)];
            $entry = new Entry($feed, 'quiet-' . $index, null, 'quiet', $published, $published);
            $this->entityManager->persist($entry);
            $entries[] = $entry;
        }
        $this->entityManager->flush();

        return $entries;
    }

    /** Moved relative to its own id: MySQL keeps counting from the highest id any earlier test used. */
    private function persistFarEntry(Feed $feed, string $title): Entry
    {
        $entry = $this->persistEntry($feed, $title);
        $id = $entry->requireId() + self::FAR_ID_GAP;
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry SET id = :moved WHERE id = :persisted',
            ['moved' => $id, 'persisted' => $entry->requireId()],
        );
        $this->entityManager->clear();
        $moved = $this->entityManager->find(Entry::class, $id);
        self::assertInstanceOf(Entry::class, $moved);

        return $moved;
    }

    private function startBackfill(User $user, RuleConditionKind $kind, string $rule): Rule
    {
        return $this->startBackfillOf($this->persistRule($user, $kind, $rule));
    }

    private function startOpenBackfill(Rule $rule): Rule
    {
        $rule->startBackfill();
        $this->entityManager->flush();

        return $rule;
    }

    private function startBackfillOf(Rule $rule): Rule
    {
        $rule->startBackfill();
        $rule->fixBackfillCeiling((new RuleCandidateRepository($this->entityManager))->findNewestEntryId());
        $this->entityManager->flush();

        return $rule;
    }

    private function deadlineIn(int $seconds): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->modify(sprintf('%+d seconds', $seconds));
    }

    private function reloadRule(Rule $rule): Rule
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Rule::class, $rule->requireId());
        self::assertInstanceOf(Rule::class, $reloaded);

        return $reloaded;
    }

    private function findManaged(Feed $feed): Feed
    {
        $managed = $this->entityManager->find(Feed::class, $feed->requireId());
        self::assertInstanceOf(Feed::class, $managed);

        return $managed;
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
