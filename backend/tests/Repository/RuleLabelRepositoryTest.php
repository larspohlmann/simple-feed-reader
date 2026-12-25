<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryLabelRule;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\User;
use App\Repository\EntryListRepository;
use App\Repository\RuleLabelRepository;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Library\Label\RuleActionHandler\LabelActionHandler;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\PersistsEntryCopies;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SimulatedFailure;
use Doctrine\ORM\TransactionRequiredException;

final class RuleLabelRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use PersistsEntryCopies;
    use SeedsUsers;

    private const string HAND_LABELLED_AT = '2026-12-24 10:00:00';

    private User $user;

    private Feed $feed;

    private Entry $entry;

    private Label $work;

    private Rule $first;

    private Rule $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->user('rule-labels@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->subscribe($this->user, $this->feed);
        $this->entry = $this->persistEntry($this->feed, 'A tablet');
        $this->work = $this->labelNamed($this->user, 'Work');
        $this->first = $this->persistLabelingRule($this->work, 'tablet');
        $this->second = $this->persistLabelingRule($this->work, 'a');
    }

    public function testSettingALabelByHandKeepsItsRules(): void
    {
        $this->matchBothRules($this->entry);

        $this->labeling()->attach($this->work, self::getContainer()->get(EntryListRepository::class)
            ->getRowForUser($this->user->requireId(), $this->entry->requireId()));

        self::assertSame([[$this->entry->requireId(), null]], $this->findLabelRows($this->work));
        self::assertCount(2, $this->findMatchRows($this->work));
    }

    public function testRemovingOneOfTwoRulesLeavesTheLabel(): void
    {
        $this->matchBothRules($this->entry);
        $labeledAt = $this->readLabeledAt($this->work, $this->entry);

        self::assertSame(
            [$this->entry->requireId()],
            $this->deleteForRule($this->first),
        );

        self::assertSame(
            [[$this->entry->requireId(), $this->second->requireId()]],
            $this->findLabelRows($this->work),
        );
        self::assertSame($labeledAt, $this->readLabeledAt($this->work, $this->entry));
    }

    public function testRemovingTheLastRuleTakesTheLabelOff(): void
    {
        $onlyFirst = $this->persistEntry($this->feed, 'Only the first');
        $this->matchBothRules($this->entry);
        $this->match($this->first, $onlyFirst);

        self::assertSame(
            [$this->entry->requireId(), $onlyFirst->requireId()],
            $this->deleteForRule($this->first),
        );
        self::assertSame(
            [[$this->entry->requireId(), $this->second->requireId()]],
            $this->findLabelRows($this->work),
        );

        $this->deleteForRule($this->second);
        self::assertSame([], $this->findLabelRows($this->work));
    }

    public function testRemovingARuleTakesItsLabelOffWhereARuleOfAnotherLabelStays(): void
    {
        $later = $this->labelNamed($this->user, 'Later');
        $setsLater = $this->persistLabelingRule($later);
        $strangersLabel = $this->labelNamed($this->user('stranger@example.com'), 'Work');
        $strangersRule = $this->persistLabelingRule($strangersLabel);
        foreach ([$this->first, $setsLater, $strangersRule] as $rule) {
            $this->match($rule, $this->entry);
        }

        $this->deleteForRule($this->first);

        self::assertSame([], $this->findLabelRows($this->work));
        self::assertCount(1, $this->findLabelRows($later));
        self::assertCount(1, $this->findLabelRows($strangersLabel));
    }

    public function testRemovingARuleLeavesTheHandLabel(): void
    {
        $this->attachLabel($this->work, $this->entry);
        $this->match($this->first, $this->entry);

        self::assertSame(
            [$this->entry->requireId()],
            $this->deleteForRule($this->first),
        );

        self::assertSame([[$this->entry->requireId(), null]], $this->findLabelRows($this->work));
        self::assertSame(self::HAND_LABELLED_AT, $this->readLabeledAt($this->work, $this->entry));
        self::assertSame([], $this->findMatchRows($this->work));
    }

    public function testRemovingARuleNeedsTheCallersTransaction(): void
    {
        $this->match($this->first, $this->entry);

        $this->expectException(TransactionRequiredException::class);

        $this->ruleLabels()->deleteForRule($this->first->requireId(), []);
    }

    public function testAReleasedRuleLeavesItsLabelToTheReader(): void
    {
        $this->match($this->first, $this->entry);
        $labeledAt = $this->readLabeledAt($this->work, $this->entry);

        self::assertSame([$this->entry->requireId()], $this->handOverToReader($this->first));

        self::assertSame([[$this->entry->requireId(), null]], $this->findLabelRows($this->work));
        self::assertSame($labeledAt, $this->readLabeledAt($this->work, $this->entry));
        self::assertSame([], $this->findMatchRows($this->work));
    }

    public function testAReleasedRuleLeavesTheLabelOfAnotherRuleToThatRule(): void
    {
        $this->matchBothRules($this->entry);

        self::assertSame([$this->entry->requireId()], $this->handOverToReader($this->first));

        self::assertSame(
            [[$this->entry->requireId(), $this->second->requireId()]],
            $this->findLabelRows($this->work),
        );
        $this->deleteForRule($this->second);
        self::assertSame([], $this->findLabelRows($this->work));
    }

    public function testAReleasedRuleLeavesOtherLabelsAlone(): void
    {
        $later = $this->labelNamed($this->user, 'Later');
        $setsLater = $this->persistLabelingRule($later);
        $strangersLabel = $this->labelNamed($this->user('stranger@example.com'), 'Work');
        $strangersRule = $this->persistLabelingRule($strangersLabel);
        foreach ([$this->first, $setsLater, $strangersRule] as $rule) {
            $this->match($rule, $this->entry);
        }

        $this->handOverToReader($this->first);

        $entryId = $this->entry->requireId();
        self::assertSame([[$entryId, null]], $this->findLabelRows($this->work));
        self::assertSame([[$entryId, $setsLater->requireId()]], $this->findLabelRows($later));
        self::assertSame([[$entryId, $strangersRule->requireId()]], $this->findLabelRows($strangersLabel));
    }

    public function testMoreLabelsThanOneStatementTakesStayWithTheReader(): void
    {
        $labelledAt = new \DateTimeImmutable(self::HAND_LABELLED_AT);
        for ($index = 0; $index < 501; ++$index) {
            $entry = new Entry($this->feed, 'bulk-' . $index, null, 'A tablet', $labelledAt, $labelledAt);
            $this->entityManager->persist($entry);
            $this->entityManager->persist(new EntryLabel($this->work, $entry, $labelledAt, false));
            $this->entityManager->persist(new EntryLabelRule($this->first, $entry));
        }
        $this->entityManager->flush();

        self::assertCount(501, $this->handOverToReader($this->first));

        self::assertSame([], $this->findMatchRows($this->work));
        self::assertSame(501, $this->entityManager->getRepository(EntryLabel::class)->count(['byHand' => true]));
    }

    public function testDroppedFeedsTakeOnlyThatRulesRowsThere(): void
    {
        $droppedFeed = $this->persistFeed('https://example.com/dropped.xml');
        $inBoth = $this->persistEntry($droppedFeed, 'Both rules');
        $inFirst = $this->persistEntry($droppedFeed, 'The first rule');
        $this->matchBothRules($this->entry);
        $this->matchBothRules($inBoth);
        $this->match($this->first, $inFirst);

        self::assertSame(
            [$inBoth->requireId(), $inFirst->requireId()],
            $this->deleteForRule($this->first, [$this->feed->requireId()]),
        );

        self::assertSame(
            [
                [$this->entry->requireId(), $this->first->requireId()],
                [$this->entry->requireId(), $this->second->requireId()],
                [$inBoth->requireId(), $this->second->requireId()],
            ],
            $this->findLabelRows($this->work),
        );
    }

    public function testTakingALabelOffClearsTheRulesOfEveryCopy(): void
    {
        [$entry, $copy] = $this->persistItemCopies($this->user);
        $this->matchBothRules($entry);
        $this->attachLabel($this->work, $copy);
        $this->match($this->first, $copy);
        $later = $this->labelNamed($this->user, 'Later');
        $setsLater = $this->persistLabelingRule($later);
        $this->match($setsLater, $entry);

        self::assertSame([$entry->requireId()], $this->labeling()->detach($this->work, $entry));

        self::assertSame([[$copy->requireId(), null]], $this->findLabelRows($this->work));
        self::assertSame(self::HAND_LABELLED_AT, $this->readLabeledAt($this->work, $copy));
        self::assertSame([], $this->findMatchRows($this->work));
        self::assertSame([[$entry->requireId(), $setsLater->requireId()]], $this->findLabelRows($later));
    }

    public function testALabelNoRuleSetsLocksAndDeletesNoMatch(): void
    {
        $own = $this->labelNamed($this->user, 'Own');
        $this->attachLabel($own, $this->entry);
        $this->recorder()->reset();

        $this->entityManager->wrapInTransaction(function () use ($own): void {
            $this->ruleLabels()->deleteForLabel($own->requireId(), [$this->entry->requireId()]);
        });

        self::assertSame([], $this->recorder()->queriesMatching('entry_label_rule'));
    }

    public function testForgettingFeedsLeavesTheRulesOfOthersAndHandLabels(): void
    {
        $byHand = $this->persistEntry($this->feed, 'By hand');
        $this->attachLabel($this->work, $byHand);
        $this->match($this->first, $byHand);
        $this->matchBothRules($this->entry);
        $elsewhere = $this->persistEntry($this->persistFeed('https://example.com/other.xml'), 'Elsewhere');
        $this->match($this->first, $elsewhere);
        $strangersLabel = $this->labelNamed($this->user('stranger@example.com'), 'Work');
        $this->match($this->persistLabelingRule($strangersLabel), $this->entry);

        $this->ruleLabels()->deleteInFeeds($this->user->requireId(), [$this->feed->requireId()]);

        self::assertSame(
            [[$byHand->requireId(), null], [$elsewhere->requireId(), $this->first->requireId()]],
            $this->findLabelRows($this->work),
        );
        self::assertSame([[$elsewhere->requireId(), $this->first->requireId()]], $this->findMatchRows($this->work));
        self::assertCount(1, $this->findLabelRows($strangersLabel));
    }

    public function testForgettingFeedsKeepsTheLabelOfARuleThatMatchedMeanwhile(): void
    {
        $this->match($this->first, $this->entry);
        $this->recorder()->interruptBefore('DELETE FROM entry_label_rule', function (): void {
            $this->match($this->persistLabelingRule($this->work, 'new'), $this->entry);
        });

        $this->ruleLabels()->deleteInFeeds($this->user->requireId(), [$this->feed->requireId()]);

        self::assertCount(1, $this->findLabelRows($this->work));
        self::assertNotContains($this->first->requireId(), array_column($this->findMatchRows($this->work), 1));
    }

    public function testTakingALabelOffThatBreaksOffLeavesTheLabelAndItsRules(): void
    {
        $this->matchBothRules($this->entry);
        $this->recorder()->failQueriesMatching('DELETE FROM entry_label WHERE');

        try {
            $this->labeling()->detach($this->work, $this->entry);
            self::fail('Taking the label off did not break off.');
        } catch (SimulatedFailure) {
        }

        self::assertCount(2, $this->findLabelRows($this->work));
    }

    public function testForgettingEntriesTakesTheRulesOfEveryReader(): void
    {
        $byHand = $this->persistEntry($this->feed, 'By hand');
        $this->attachLabel($this->work, $byHand);
        $this->match($this->first, $byHand);
        $this->matchBothRules($this->entry);
        $strangersLabel = $this->labelNamed($this->user('stranger@example.com'), 'Work');
        $this->match($this->persistLabelingRule($strangersLabel), $this->entry);

        $this->ruleLabels()->deleteForEntries([$this->entry->requireId(), $byHand->requireId()]);

        self::assertSame([[$byHand->requireId(), null]], $this->findLabelRows($this->work));
        self::assertSame([], $this->findMatchRows($this->work));
        self::assertSame([], $this->findLabelRows($strangersLabel));
    }

    /**
     * @param list<int> $keptFeedIds
     *
     * @return list<int>
     */
    private function deleteForRule(Rule $rule, array $keptFeedIds = []): array
    {
        return $this->entityManager->wrapInTransaction(
            fn (): array => $this->ruleLabels()->deleteForRule($rule->requireId(), $keptFeedIds),
        );
    }

    /** @return list<int> */
    private function handOverToReader(Rule $rule): array
    {
        return $this->entityManager->wrapInTransaction(
            fn (): array => $this->ruleLabels()->handOverToReader($rule->requireId()),
        );
    }

    private function matchBothRules(Entry $entry): int
    {
        return self::getContainer()->get(LabelActionHandler::class)->apply([
            new RuleMatchModel(RuleModel::fromRule($this->first, null), $entry->requireId()),
            new RuleMatchModel(RuleModel::fromRule($this->second, null), $entry->requireId()),
        ]);
    }

    private function match(Rule $rule, Entry $entry): int
    {
        return self::getContainer()->get(LabelActionHandler::class)->apply([
            new RuleMatchModel(RuleModel::fromRule($rule, null), $entry->requireId()),
        ]);
    }

    private function recorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);

        return $recorder;
    }

    private function labeling(): EntryLabeling
    {
        return self::getContainer()->get(EntryLabeling::class);
    }

    private function ruleLabels(): RuleLabelRepository
    {
        return self::getContainer()->get(RuleLabelRepository::class);
    }
}
