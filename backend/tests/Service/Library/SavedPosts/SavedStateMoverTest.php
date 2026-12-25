<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\SavedPosts;

use App\Entity\BackedUpReadMark;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryLabelRemoval;
use App\Entity\EntryLabelRule;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\DatabasePlatform;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryShareRepository;
use App\Service\Library\SavedPosts\SavedStateMover;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SavedPostFixtures;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SimulatedFailure;
use App\Tests\Support\StateMarks;
use PHPUnit\Framework\Attributes\TestWith;

final class SavedStateMoverTest extends DbTestCase
{
    use NamesLabels;
    use SeedsUsers;

    private const string READ_AT = '2026-10-16 08:00:00';
    private const string VIEWED_AT = '2026-10-16 08:05:00';
    private const string EARLIER_LABELING = '2026-10-17 09:00:00';
    private const string LATER_LABELING = '2026-10-18 09:00:00';

    private User $user;

    private Entry $source;

    private Entry $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->user('mover@example.test');
        $feed = new Feed('https://mover.example/feed.xml');
        $this->entityManager->persist($feed);
        $this->source = SavedPostFixtures::entry($this->entityManager, $feed, 'source', 'https://mover.example/1');
        $this->target = SavedPostFixtures::entry($this->entityManager, $feed, 'target', 'https://mover.example/2');
    }

    public function testTheTargetTakesTheFlagsAndTheSourceLosesThemWithoutTheCallerFlushing(): void
    {
        $state = SavedPostFixtures::state($this->entityManager, $this->user, $this->source);
        StateMarks::markFavorite($state);
        StateMarks::markKept($state);
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId]);
        $this->entityManager->clear();

        $target = $this->stateOf($targetId);
        self::assertTrue($target->isFavorite());
        self::assertTrue($target->isKept());
        $source = $this->stateOf($sourceId);
        self::assertFalse($source->isFavorite());
        self::assertFalse($source->isKept());
    }

    public function testALocalLikeMovesToTheSavedCopy(): void
    {
        $likedAt = new \DateTimeImmutable('2026-11-27T10:00:00Z');
        StateMarks::markLiked(SavedPostFixtures::state($this->entityManager, $this->user, $this->source), $likedAt);
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId]);
        $this->entityManager->clear();

        self::assertEquals($likedAt, $this->stateOf($targetId)->getLikedAt());
        self::assertFalse($this->stateOf($sourceId)->isLiked());
    }

    public function testTheEarlierLikeSurvivesWhenBothCopiesAreLiked(): void
    {
        $earlier = new \DateTimeImmutable('2026-11-20T10:00:00Z');
        $later = new \DateTimeImmutable('2026-11-27T10:00:00Z');
        StateMarks::markLiked(SavedPostFixtures::state($this->entityManager, $this->user, $this->source), $later);
        StateMarks::markLiked(SavedPostFixtures::state($this->entityManager, $this->user, $this->target), $earlier);
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId]);
        $this->entityManager->clear();

        self::assertEquals($earlier, $this->stateOf($targetId)->getLikedAt());
    }

    public function testASourceLikedEarlierReplacesALaterLikeOnTheTarget(): void
    {
        $earlier = new \DateTimeImmutable('2026-11-20T10:00:00Z');
        StateMarks::markLiked(SavedPostFixtures::state($this->entityManager, $this->user, $this->source), $earlier);
        StateMarks::markLiked(
            SavedPostFixtures::state($this->entityManager, $this->user, $this->target),
            new \DateTimeImmutable('2026-11-27T10:00:00Z'),
        );
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId]);
        $this->entityManager->clear();

        self::assertEquals($earlier, $this->stateOf($targetId)->getLikedAt());
    }

    public function testTheTargetTakesTheSharedInstantAndTheSourceLosesIt(): void
    {
        $sharedAt = new \DateTimeImmutable('2026-10-02T10:00:00Z');
        EntryShareFixtures::share($this->entityManager, $this->user, $this->source, $sharedAt);
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId]);
        $this->entityManager->clear();

        self::assertEquals($sharedAt, $this->sharedAtOf($targetId));
        self::assertNull($this->sharedAtOf($sourceId));
    }

    public function testATargetSharedLaterKeepsItsLaterShareInstant(): void
    {
        $laterShare = new \DateTimeImmutable('2026-10-09T10:00:00Z');
        EntryShareFixtures::share(
            $this->entityManager,
            $this->user,
            $this->source,
            new \DateTimeImmutable('2026-10-02T10:00:00Z'),
        );
        EntryShareFixtures::share($this->entityManager, $this->user, $this->target, $laterShare);
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId]);
        $this->entityManager->clear();

        self::assertEquals($laterShare, $this->sharedAtOf($targetId));
        self::assertNull($this->sharedAtOf($sourceId));
    }

    public function testASourceSharedLaterMovesItsLaterShareInstantOntoTheTarget(): void
    {
        $laterShare = new \DateTimeImmutable('2026-10-09T10:00:00Z');
        EntryShareFixtures::share($this->entityManager, $this->user, $this->source, $laterShare);
        EntryShareFixtures::share(
            $this->entityManager,
            $this->user,
            $this->target,
            new \DateTimeImmutable('2026-10-02T10:00:00Z'),
        );
        $this->entityManager->flush();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$this->source->requireId() => $targetId]);
        $this->entityManager->clear();

        self::assertEquals($laterShare, $this->sharedAtOf($targetId));
    }

    public function testTwoSourcesOntoOneTargetLeaveTheLaterShareInstantAndNoSourceShare(): void
    {
        $feed = $this->source->getFeed();
        $otherSource = SavedPostFixtures::entry($this->entityManager, $feed, 'other', 'https://mover.example/3');
        $laterShare = new \DateTimeImmutable('2026-10-09T10:00:00Z');
        EntryShareFixtures::share($this->entityManager, $this->user, $this->source, $laterShare);
        EntryShareFixtures::share(
            $this->entityManager,
            $this->user,
            $otherSource,
            new \DateTimeImmutable('2026-10-02T10:00:00Z'),
        );
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $otherSourceId = $otherSource->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId, $otherSourceId => $targetId]);
        $this->entityManager->clear();

        self::assertEquals($laterShare, $this->sharedAtOf($targetId));
        self::assertNull($this->sharedAtOf($sourceId));
        self::assertNull($this->sharedAtOf($otherSourceId));
    }

    public function testAHiddenSourceHidesTheNewTargetFromTheSameInstant(): void
    {
        $hiddenAt = new \DateTimeImmutable('2026-10-16 08:30:00');
        $state = SavedPostFixtures::state($this->entityManager, $this->user, $this->source);
        StateMarks::markFavorite($state);
        $state->hide($hiddenAt);
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId]);
        $this->entityManager->clear();

        $target = $this->stateOf($targetId);
        self::assertTrue($target->isHidden());
        self::assertEquals($hiddenAt, $target->getHiddenAt());
    }

    public function testAnUnhiddenSourceLeavesTheNewTargetUnhidden(): void
    {
        $state = SavedPostFixtures::state($this->entityManager, $this->user, $this->source);
        StateMarks::markKept($state);
        $this->entityManager->flush();
        $sourceId = $this->source->requireId();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), [$sourceId => $targetId]);
        $this->entityManager->clear();

        $target = $this->stateOf($targetId);
        self::assertFalse($target->isHidden());
        self::assertNull($target->getHiddenAt());
    }

    /** A row would say "unread" and so beat the feed's mark-all-read date. */
    public function testASourceWithoutAnyStateGivesTheTargetNone(): void
    {
        $this->moveSourceToTarget();

        self::assertSame(0, $this->entityManager->getRepository(EntryState::class)->count([]));
    }

    public function testAMoveOfLabelsThatBreaksOffLeavesTheMarkOnTheSource(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $this->attachLabelByRule($work, $this->target, $rule);
        $this->markTakenOff($work, $this->source);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->failQueriesMatching('DELETE FROM entry_label WHERE');

        try {
            $this->moveSourceToTarget();
            self::fail('The move did not break off.');
        } catch (SimulatedFailure) {
        }

        self::assertSame([$this->source->requireId()], $this->findTakenOffEntryIds($work));
        self::assertSame([[$this->target->requireId(), $rule->requireId()]], $this->findLabelRows($work));
    }

    public function testTheReadMarkAndTheOpeningCarryOver(): void
    {
        $state = SavedPostFixtures::state($this->entityManager, $this->user, $this->source);
        $state->hide(new \DateTimeImmutable(self::READ_AT));
        $state->markViewed(new \DateTimeImmutable(self::VIEWED_AT));
        $this->entityManager->flush();

        $this->moveSourceToTarget();

        $target = $this->stateOf($this->target->requireId());
        self::assertTrue($target->isHidden());
        self::assertSame(self::READ_AT, $target->getHiddenAt()?->format('Y-m-d H:i:s'));
        self::assertSame(self::VIEWED_AT, $target->getViewedAt()?->format('Y-m-d H:i:s'));
    }

    public function testAReadMarkWithoutAnInstantStaysRead(): void
    {
        SavedPostFixtures::state($this->entityManager, $this->user, $this->source)
            ->restoreReadMark(new BackedUpReadMark(true, null));
        $this->entityManager->flush();

        $this->moveSourceToTarget();

        self::assertTrue($this->stateOf($this->target->requireId())->isHidden());
    }

    public function testATargetAlreadySavedStaysSaved(): void
    {
        SavedPostFixtures::state($this->entityManager, $this->user, $this->source);
        StateMarks::markFavorite(SavedPostFixtures::state($this->entityManager, $this->user, $this->target));
        $this->entityManager->flush();

        $this->moveSourceToTarget();

        self::assertTrue($this->stateOf($this->target->requireId())->isFavorite());
    }

    public function testMoveCarriesLabelsOntoTheSavedCopy(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $readLater = $this->labelNamed($this->user, 'Read later');
        $this->attachLabel($work, $this->source);
        $this->attachLabel($work, $this->target);
        $this->attachLabel($readLater, $this->target);

        $this->moveSourceToTarget();

        self::assertSame(['Read later', 'Work'], $this->labelNamesOn($this->user, $this->target->requireId()));
        self::assertSame([], $this->labelNamesOn($this->user, $this->source->requireId()));
    }

    public function testTwoSourcesOntoOneTargetLeaveEachLabelOnceOnTheTarget(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $otherSource = $this->persistOtherSource();
        $this->attachLabel($work, $this->source, new \DateTimeImmutable(self::LATER_LABELING));
        $this->attachLabel($work, $otherSource, new \DateTimeImmutable(self::EARLIER_LABELING));

        $this->moveBothSourcesToTarget($otherSource);

        self::assertSame(['Work'], $this->labelNamesOn($this->user, $this->target->requireId()));
        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testAMovedLabelKeepsItsDate(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $readLater = $this->labelNamed($this->user, 'Read later');
        $this->attachLabel($work, $this->source, new \DateTimeImmutable(self::EARLIER_LABELING));
        $this->attachLabel($readLater, $this->source, new \DateTimeImmutable(self::LATER_LABELING));

        $this->moveSourceToTarget();

        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
        self::assertSame(self::LATER_LABELING, $this->readLabeledAt($readLater, $this->target));
    }

    public function testATargetAlreadyLabelledKeepsItsOwnDate(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $this->attachLabel($work, $this->source, new \DateTimeImmutable(self::EARLIER_LABELING));
        $this->attachLabel($work, $this->target, new \DateTimeImmutable(self::LATER_LABELING));

        $this->moveSourceToTarget();

        self::assertSame(self::LATER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testAnotherUsersLabelOnTheSourceStaysWhereItIs(): void
    {
        $stranger = $this->user('stranger@example.test');
        $this->attachLabel($this->labelNamed($stranger, 'Theirs'), $this->source);
        $this->attachLabel($this->labelNamed($this->user, 'Mine'), $this->source);

        $this->moveSourceToTarget();

        self::assertSame(['Theirs'], $this->labelNamesOn($stranger, $this->source->requireId()));
        self::assertSame([], $this->labelNamesOn($stranger, $this->target->requireId()));
        self::assertSame(['Mine'], $this->labelNamesOn($this->user, $this->target->requireId()));
    }

    #[TestWith([true], 'all feeds')]
    #[TestWith([false], 'the target\'s feed is chosen')]
    public function testARuleLabelStaysTheRulesWhereTheRuleStillCovers(bool $isForAllFeeds): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $isForAllFeeds
            ? $this->persistLabelingRule($work)
            : $this->persistRuleOnFeed($work, $this->target->getFeed());
        $this->attachLabelByRule($work, $this->source, $rule, new \DateTimeImmutable(self::EARLIER_LABELING));

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), $rule->requireId()]], $this->findLabelRows($work));
        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testARuleLabelBecomesAHandLabelWhereTheRuleDoesNotCover(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistRuleOnFeed($work, $this->persistFeed('https://chosen.example/feed.xml'));
        $this->attachLabelByRule($work, $this->source, $rule, new \DateTimeImmutable(self::EARLIER_LABELING));

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($work));
        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testAHandLabelWinsOverARuleLabelOnTheTarget(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $this->attachLabel($work, $this->source, new \DateTimeImmutable(self::EARLIER_LABELING));
        $this->attachLabelByRule(
            $work,
            $this->target,
            $this->persistLabelingRule($work),
            new \DateTimeImmutable(self::LATER_LABELING),
        );

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($work));
        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testOfTwoHandLabelsTheEarlierDateReplacesARuleLabelOnTheTarget(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $other = $this->persistOtherSource();
        $this->attachLabel($work, $this->source, new \DateTimeImmutable(self::LATER_LABELING));
        $this->attachLabel($work, $other, new \DateTimeImmutable(self::EARLIER_LABELING));
        $this->attachLabelByRule($work, $this->target, $this->persistLabelingRule($work));

        $this->moveBothSourcesToTarget($other);

        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($work));
        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testARuleLabelLeavesAHandLabelOnTheTargetAsItIs(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $this->attachLabelByRule($work, $this->source, $this->persistLabelingRule($work));
        $this->attachLabel($work, $this->target, new \DateTimeImmutable(self::LATER_LABELING));

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($work));
        self::assertSame(self::LATER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testATargetAnotherRuleLabelledStaysThatRules(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $elsewhere = $this->persistRuleOnFeed($work, $this->persistFeed('https://chosen.example/feed.xml'));
        $covering = $this->persistLabelingRule($work, 'covering');
        $this->attachLabelByRule($work, $this->source, $elsewhere);
        $this->attachLabelByRule($work, $this->target, $covering);

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), $covering->requireId()]], $this->findLabelRows($work));
    }

    public function testRemovalMarksMoveAlong(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $this->attachLabelByRule($work, $this->target, $this->persistLabelingRule($work));
        $this->markTakenOff($work, $this->source);

        $this->moveSourceToTarget();

        self::assertSame([], $this->findLabelRows($work));
        self::assertSame([$this->target->requireId()], $this->findTakenOffEntryIds($work));
    }

    #[TestWith([true], 'covered')]
    #[TestWith([false], 'not covered')]
    public function testARuleLabelDoesNotArriveWhereTheLabelWasTakenOff(bool $isForAllFeeds): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $isForAllFeeds
            ? $this->persistLabelingRule($work)
            : $this->persistRuleOnFeed($work, $this->persistFeed('https://chosen.example/feed.xml'));
        $this->attachLabelByRule($work, $this->source, $rule);
        $this->markTakenOff($work, $this->target);

        $this->moveSourceToTarget();

        self::assertSame([], $this->findLabelRows($work));
        self::assertSame([$this->target->requireId()], $this->findTakenOffEntryIds($work));
    }

    #[TestWith([true], 'the label is on the source')]
    #[TestWith([false], 'the label is on the target')]
    public function testAHandLabelBeatsARemovalMark(bool $isLabelOnSource): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $this->attachLabel($work, $isLabelOnSource ? $this->source : $this->target);
        $this->markTakenOff($work, $isLabelOnSource ? $this->target : $this->source);

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($work));
        self::assertSame([], $this->findTakenOffEntryIds($work));
    }

    public function testAMarkOnlyConcernsItsOwnLabel(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $readLater = $this->labelNamed($this->user, 'Read later');
        $rule = $this->persistLabelingRule($work);
        $this->attachLabelByRule($work, $this->source, $rule);
        $this->attachLabel($readLater, $this->target);
        $this->markTakenOff($readLater, $this->source);
        $this->markTakenOff($this->labelNamed($this->user, 'Unwanted'), $this->source);

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), $rule->requireId()]], $this->findLabelRows($work));
        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($readLater));
        self::assertSame(
            [$this->target->requireId()],
            $this->findTakenOffEntryIds($this->labelNamed($this->user, 'Unwanted')),
        );
    }

    #[TestWith([true], 'the hand label comes first')]
    #[TestWith([false], 'the hand label comes last')]
    public function testOfTwoSourcesAHandLabelWinsOverARuleLabelAndAMark(bool $isHandFirst): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $readLater = $this->labelNamed($this->user, 'Read later');
        $other = $this->persistOtherSource();
        [$byHand, $byRule] = $isHandFirst ? [$this->source, $other] : [$other, $this->source];
        $this->attachLabel($work, $byHand, new \DateTimeImmutable(self::LATER_LABELING));
        $this->attachLabelByRule($work, $byRule, $this->persistLabelingRule($work));
        $this->attachLabel($readLater, $byHand);
        $this->markTakenOff($readLater, $byRule);

        $this->moveBothSourcesToTarget($other);

        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($work));
        self::assertSame(self::LATER_LABELING, $this->readLabeledAt($work, $this->target));
        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($readLater));
        self::assertSame([], $this->findTakenOffEntryIds($readLater));
    }

    public function testOfTwoSourcesAMarkWinsOverARuleLabel(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $other = $this->persistOtherSource();
        $elsewhere = $this->persistRuleOnFeed($work, $this->persistFeed('https://chosen.example/feed.xml'));
        $this->attachLabelByRule($work, $this->source, $elsewhere);
        $this->markTakenOff($work, $other);

        $this->moveBothSourcesToTarget($other);

        self::assertSame([], $this->findLabelRows($work));
        self::assertSame([$this->target->requireId()], $this->findTakenOffEntryIds($work));
    }

    public function testOfTwoSourcesTheRuleThatCoversTheTargetKeepsTheLabel(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $other = $this->persistOtherSource();
        $elsewhere = $this->persistRuleOnFeed($work, $this->persistFeed('https://chosen.example/feed.xml'));
        $covering = $this->persistLabelingRule($work, 'covering');
        $this->attachLabelByRule($work, $this->source, $elsewhere, new \DateTimeImmutable(self::EARLIER_LABELING));
        $this->attachLabelByRule($work, $other, $covering, new \DateTimeImmutable(self::LATER_LABELING));

        $this->moveBothSourcesToTarget($other);

        self::assertSame([[$this->target->requireId(), $covering->requireId()]], $this->findLabelRows($work));
        self::assertSame(self::LATER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testOfTwoSourcesTheRulesOfBothSetTheLabel(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $other = $this->persistOtherSource();
        $lowest = $this->persistLabelingRule($work, 'lowest');
        $second = $this->persistLabelingRule($work, 'second');
        $this->attachLabelByRule($work, $this->source, $second);
        $this->attachLabelByRule($work, $other, $lowest);

        $this->moveBothSourcesToTarget($other);

        $targetId = $this->target->requireId();
        self::assertSame(
            [[$targetId, $lowest->requireId()], [$targetId, $second->requireId()]],
            $this->findLabelRows($work),
        );
    }

    public function testBothRulesOfALabelMoveAlong(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        [$first, $second] = [$this->persistLabelingRule($work, 'first'), $this->persistLabelingRule($work, 'second')];
        $this->attachLabelByRule($work, $this->source, $first, new \DateTimeImmutable(self::EARLIER_LABELING));
        $this->storeMatchRow($second, $this->source);

        $this->moveSourceToTarget();

        $targetId = $this->target->requireId();
        self::assertSame(
            [[$targetId, $first->requireId()], [$targetId, $second->requireId()]],
            $this->findLabelRows($work),
        );
        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    #[TestWith([true], 'the covering rule was stored first')]
    #[TestWith([false], 'the covering rule was stored last')]
    public function testOnlyTheRulesThatCoverTheTargetMove(bool $isCoveringFirst): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $covering = $isCoveringFirst ? $this->persistLabelingRule($work, 'covering') : null;
        $elsewhere = $this->persistRuleOnFeed($work, $this->persistFeed('https://chosen.example/feed.xml'));
        $covering ??= $this->persistLabelingRule($work, 'covering');
        $this->attachLabelByRule($work, $this->source, $elsewhere);
        $this->storeMatchRow($covering, $this->source);

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), $covering->requireId()]], $this->findLabelRows($work));
    }

    public function testTheRulesOfAHandLabelMoveAlong(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $covering = $this->persistLabelingRule($work, 'covering');
        $elsewhere = $this->persistRuleOnFeed($work, $this->persistFeed('https://chosen.example/feed.xml'));
        $this->attachLabel($work, $this->source, new \DateTimeImmutable(self::EARLIER_LABELING));
        $this->storeMatchRow($covering, $this->source);
        $this->storeMatchRow($elsewhere, $this->source);

        $this->moveSourceToTarget();

        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($work));
        self::assertSame([[$this->target->requireId(), $covering->requireId()]], $this->findMatchRows($work));
        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    #[TestWith([true], 'taken off the target')]
    #[TestWith([false], 'taken off another source')]
    public function testNoRuleMovesWhereTheLabelWasTakenOff(bool $isTakenOffTarget): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $other = $this->persistOtherSource();
        $this->attachLabelByRule($work, $this->source, $this->persistLabelingRule($work));
        $this->attachLabelByRule($work, $this->target, $this->persistLabelingRule($work, 'on the target'));
        $this->markTakenOff($work, $isTakenOffTarget ? $this->target : $other);

        $this->moveBothSourcesToTarget($other);

        self::assertSame([], $this->findLabelRows($work));
        self::assertSame([], $this->findMatchRows($work));
        self::assertSame([$this->target->requireId()], $this->findTakenOffEntryIds($work));
    }

    public function testAHandLabelLiftsTheRemovalForTheRulesThatMoveWithIt(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $other = $this->persistOtherSource();
        $rule = $this->persistLabelingRule($work);
        $this->attachLabel($work, $this->source, new \DateTimeImmutable(self::LATER_LABELING));
        $this->attachLabelByRule($work, $other, $rule, new \DateTimeImmutable(self::EARLIER_LABELING));
        $this->markTakenOff($work, $this->target);

        $this->moveBothSourcesToTarget($other);

        self::assertSame([[$this->target->requireId(), null]], $this->findLabelRows($work));
        self::assertSame(self::LATER_LABELING, $this->readLabeledAt($work, $this->target));
        self::assertSame([[$this->target->requireId(), $rule->requireId()]], $this->findMatchRows($work));
        self::assertSame([], $this->findTakenOffEntryIds($work));
    }

    public function testOfTwoHandLabelsTheEarlierDateCountsThoughARuleSetsTheLater(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $other = $this->persistOtherSource();
        $this->attachLabel($work, $this->source, new \DateTimeImmutable(self::LATER_LABELING));
        $this->storeMatchRow($this->persistLabelingRule($work), $this->source);
        $this->attachLabel($work, $other, new \DateTimeImmutable(self::EARLIER_LABELING));

        $this->moveBothSourcesToTarget($other);

        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
    }

    public function testMySqlLocksTheRulesAndTheirMatchesBeforeAMoveWritesALabel(): void
    {
        if (!DatabasePlatform::isMySql($this->entityManager->getConnection())) {
            self::markTestSkipped('Only MySQL locks rows.');
        }
        $work = $this->labelNamed($this->user, 'Work');
        $this->attachLabelByRule($work, $this->source, $this->persistLabelingRule($work));
        $recorder = $this->recorder();

        $this->moveSourceToTarget();

        $steps = [];
        foreach ($recorder->queries() as $sql) {
            $steps[] = match (true) {
                str_contains($sql, 'FROM rule ') && str_ends_with($sql, ' FOR SHARE') => 'rules',
                str_contains($sql, 'FROM entry_label_rule ') && str_ends_with($sql, ' FOR UPDATE') => 'matches',
                1 === preg_match('/^(INSERT IGNORE INTO|DELETE FROM) entry_label /', $sql) => 'labels',
                default => null,
            };
        }
        self::assertSame(['rules', 'matches', 'labels'], array_values(array_unique(array_filter($steps))));
    }

    public function testMySqlLocksNoGapForATargetWithoutAMatch(): void
    {
        if (!DatabasePlatform::isMySql($this->entityManager->getConnection())) {
            self::markTestSkipped('Only MySQL locks rows.');
        }
        $this->attachLabel($this->labelNamed($this->user, 'Work'), $this->source);
        $recorder = $this->recorder();

        $this->moveSourceToTarget();

        self::assertSame([], array_filter(
            $recorder->queriesMatching('FROM entry_label_rule '),
            static fn (string $sql): bool => str_ends_with($sql, ' FOR UPDATE'),
        ));
    }

    public function testAMatchStoredSinceTheLabelsWereReadLeavesNothingBehind(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $this->recorder()->interruptBefore('INTO entry_label_rule (', function () use ($work, $rule): void {
            $this->attachLabelByRule($work, $this->source, $rule);
        });

        $this->moveSourceToTarget();

        self::assertSame([], $this->findLabelRows($work));
    }

    public function testALabelWhoseRuleWentSinceItWasReadDoesNotStay(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $this->attachLabelByRule($work, $this->source, $rule);
        $this->recorder()->interruptBefore('INTO entry_label_rule (', function () use ($rule): void {
            $this->entityManager->getConnection()->delete('entry_label_rule', ['rule_id' => $rule->requireId()]);
        });

        $this->moveSourceToTarget();

        self::assertSame([], $this->findLabelRows($work));
    }

    /** Ids do not commit in order: the rule that appears has a lower one than a rule the move saw. */
    public function testALabelSetByARuleThatAppearsMeanwhileStays(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $appearing = $this->persistLabelingRule($work, 'appearing')->requireId();
        $this->persistLabelingRule($work, 'seen');
        $connection = $this->entityManager->getConnection();
        $ruleRow = $connection->fetchAssociative('SELECT * FROM rule WHERE id = ?', [$appearing]);
        self::assertIsArray($ruleRow);
        $connection->delete('rule', ['id' => $appearing]);
        $match = ['rule_id' => $appearing, 'entry_id' => $this->target->requireId()];
        $this->recorder()->interruptBefore(
            'NOT EXISTS (SELECT 1 FROM entry_label_rule held',
            function () use ($connection, $ruleRow, $match, $work): void {
                $connection->insert('rule', $ruleRow);
                $connection->insert('entry_label_rule', $match);
                $connection->insert('entry_label', [
                    'label_id' => $work->requireId(),
                    'entry_id' => $match['entry_id'],
                    'labeled_at' => self::LATER_LABELING,
                    'by_hand' => 0,
                ]);
            },
        );

        $this->moveSourceToTarget();

        self::assertSame([[$match['entry_id'], $appearing]], $this->findLabelRows($work));
    }

    public function testARuleLabelFromTheLastOfManySourcesStays(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $sources = $this->persistManySources(1001);
        $this->attachLabelByRule($work, $sources[1000], $rule);
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), array_fill_keys(
            array_map(static fn (Entry $source): int => $source->requireId(), $sources),
            $targetId,
        ));

        self::assertSame([[$targetId, $rule->requireId()]], $this->findLabelRows($work));
    }

    public function testAnotherUsersRuleLabelsAndMarksStayWhereTheyAre(): void
    {
        $stranger = $this->user('stranger@example.test');
        $theirs = $this->labelNamed($stranger, 'Theirs');
        $theirRule = $this->persistLabelingRule($theirs);
        $this->attachLabelByRule($theirs, $this->source, $theirRule);
        $this->attachLabelByRule($theirs, $this->target, $theirRule);
        $unwanted = $this->labelNamed($stranger, 'Unwanted');
        $this->markTakenOff($unwanted, $this->source);
        $markedByRule = $this->labelNamed($stranger, 'Marked, by rule');
        $this->attachLabelByRule($markedByRule, $this->target, $this->persistLabelingRule($markedByRule));
        $markedByHand = $this->labelNamed($stranger, 'Marked, by hand');
        $this->attachLabel($markedByHand, $this->target);
        $this->markTakenOff($markedByRule, $this->target);
        $this->markTakenOff($markedByHand, $this->target);
        $mine = $this->labelNamed($this->user, 'Mine');
        $this->attachLabelByRule($mine, $this->source, $this->persistLabelingRule($mine));

        $this->moveSourceToTarget();

        $theirRuleId = $theirRule->requireId();
        self::assertSame(
            [[$this->source->requireId(), $theirRuleId], [$this->target->requireId(), $theirRuleId]],
            $this->findLabelRows($theirs),
        );
        self::assertSame([$this->source->requireId()], $this->findTakenOffEntryIds($unwanted));
        self::assertCount(1, $this->findLabelRows($markedByRule));
        self::assertSame([$this->target->requireId()], $this->findTakenOffEntryIds($markedByRule));
        self::assertSame([$this->target->requireId()], $this->findTakenOffEntryIds($markedByHand));
    }

    public function testManySourcesTakeAFewStatementsAndTheEarliestDateCounts(): void
    {
        $work = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($work);
        $unwanted = $this->labelNamed($this->user, 'Unwanted');
        $sources = $this->persistManySources(501);
        foreach ($sources as $index => $source) {
            $labeledAt = new \DateTimeImmutable(500 === $index ? self::EARLIER_LABELING : self::LATER_LABELING);
            $this->entityManager->persist(new EntryLabel($work, $source, $labeledAt, false));
            $this->entityManager->persist(new EntryLabelRule($rule, $source));
            $this->entityManager->persist(new EntryLabelRemoval($unwanted, $source));
        }
        $this->entityManager->flush();
        $recorder = $this->recorder();
        $targetId = $this->target->requireId();

        $this->mover()->move($this->user->requireId(), array_fill_keys(
            array_map(static fn (Entry $source): int => $source->requireId(), $sources),
            $targetId,
        ));

        self::assertLessThan(15, \count($recorder->queriesMatching('entry_label')));
        self::assertSame([[$targetId, $rule->requireId()]], $this->findLabelRows($work));
        self::assertSame(self::EARLIER_LABELING, $this->readLabeledAt($work, $this->target));
        self::assertSame([$targetId], $this->findTakenOffEntryIds($unwanted));
    }

    private function recorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }

    /** @return list<Entry> */
    private function persistManySources(int $count): array
    {
        $sources = [];
        $publishedAt = new \DateTimeImmutable(self::READ_AT);
        for ($index = 0; $index < $count; ++$index) {
            $guid = 'many-' . $index;
            $source = new Entry($this->source->getFeed(), $guid, null, $guid, $publishedAt, $publishedAt);
            $this->entityManager->persist($source);
            $sources[] = $source;
        }
        $this->entityManager->flush();

        return $sources;
    }

    private function persistFeed(string $url): Feed
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    private function persistRuleOnFeed(Label $label, Feed $feed): Rule
    {
        $subscription = new Subscription($this->user, $feed, new \DateTimeImmutable(self::READ_AT));
        $this->entityManager->persist($subscription);
        $rule = $this->persistLabelingRule($label, 'restricted');
        $rule->restrictToSubscriptions([$subscription]);
        $this->entityManager->flush();

        return $rule;
    }

    private function persistOtherSource(): Entry
    {
        return SavedPostFixtures::entry(
            $this->entityManager,
            $this->source->getFeed(),
            'other-source',
            'https://mover.example/3',
        );
    }

    private function moveBothSourcesToTarget(Entry $otherSource): void
    {
        $targetId = $this->target->requireId();
        $this->mover()->move(
            $this->user->requireId(),
            [$this->source->requireId() => $targetId, $otherSource->requireId() => $targetId],
        );
        $this->entityManager->clear();
    }

    private function moveSourceToTarget(): void
    {
        $this->mover()->move($this->user->requireId(), [$this->source->requireId() => $this->target->requireId()]);
        $this->entityManager->clear();
    }

    private function stateOf(int $entryId): EntryState
    {
        $state = $this->entityManager->getRepository(EntryState::class)->findOneBy([
            'user' => $this->user->requireId(),
            'entry' => $entryId,
        ]);
        self::assertInstanceOf(EntryState::class, $state);

        return $state;
    }

    private function sharedAtOf(int $entryId): ?\DateTimeImmutable
    {
        /** @var EntryShareRepository $shares */
        $shares = $this->entityManager->getRepository(EntryShare::class);

        return $shares->findSharedAt($this->user->requireId(), $entryId);
    }

    /** @return list<string> */
    private function labelNamesOn(User $user, int $entryId): array
    {
        /** @var EntryLabelRepository $entryLabels */
        $entryLabels = $this->entityManager->getRepository(EntryLabel::class);

        return array_column($entryLabels->findLabelsByEntryIds($user->requireId(), [$entryId])[$entryId] ?? [], 'name');
    }

    private function mover(): SavedStateMover
    {
        /** @var SavedStateMover $mover */
        $mover = self::getContainer()->get(SavedStateMover::class);

        return $mover;
    }
}
