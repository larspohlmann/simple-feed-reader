<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label\RuleActionHandler;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Library\Label\RuleActionHandler\LabelActionHandler;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Tests\DbTestCase;
use App\Tests\Support\ChangesRulesMeanwhile;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\PersistsEntryCopies;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class LabelActionHandlerTest extends DbTestCase
{
    use ChangesRulesMeanwhile;
    use MutesEntries;
    use NamesLabels;
    use PersistsEntryCopies;
    use SeedsUsers;

    private LabelActionHandler $handler;
    private User $alice;
    private Feed $feed;
    private Label $work;

    protected function setUp(): void
    {
        parent::setUp();

        $handler = self::getContainer()->get(LabelActionHandler::class);
        self::assertInstanceOf(LabelActionHandler::class, $handler);
        $this->handler = $handler;
        $this->alice = $this->user('alice@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->work = $this->labelNamed($this->alice, 'Work');
    }

    public function testApplyLabelsEachMatchWithThePostsOwnDate(): void
    {
        $bobsLabel = $this->labelNamed($this->user('bob@example.com'), 'Work');
        $alicesRule = $this->persistLabelingRule($this->work, 'tablet');
        $bobsRule = $this->persistLabelingRule($bobsLabel, 'phone');
        $createdAt = new \DateTimeImmutable('2026-11-29 10:00:00');
        $effectiveDate = new \DateTimeImmutable('2026-11-20 08:30:00');
        $tablet = new Entry($this->feed, 'tablet', null, 'A tablet', $createdAt, $effectiveDate);
        $this->entityManager->persist($tablet);
        $phone = $this->persistEntry($this->feed, 'A phone');

        $stored = $this->handler->apply([self::match($alicesRule, $tablet), self::match($bobsRule, $phone)]);

        self::assertSame(2, $stored);
        self::assertSame([[$tablet->requireId(), $alicesRule->requireId()]], $this->findLabelRows($this->work));
        self::assertSame([[$phone->requireId(), $bobsRule->requireId()]], $this->findLabelRows($bobsLabel));
        self::assertSame('2026-11-20 08:30:00', $this->readLabeledAt($this->work, $tablet));
    }

    public function testApplyKeepsAHandLabel(): void
    {
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $this->attachLabel($this->work, $entry);
        $rule = $this->persistLabelingRule($this->work);

        self::assertSame(1, $this->handler->apply([self::match($rule, $entry)]));

        self::assertSame([[$entry->requireId(), null]], $this->findLabelRows($this->work));
        self::assertSame('2026-12-24 10:00:00', $this->readLabeledAt($this->work, $entry));
        self::assertSame([[$entry->requireId(), $rule->requireId()]], $this->findMatchRows($this->work));
    }

    public function testTwoRulesWithTheSameLabelAreBothStoredOnce(): void
    {
        $first = $this->persistLabelingRule($this->work, 'tablet');
        $second = $this->persistLabelingRule($this->work, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');

        self::assertSame(2, $this->handler->apply([self::match($first, $entry), self::match($second, $entry)]));
        self::assertSame(0, $this->handler->apply([self::match($first, $entry), self::match($second, $entry)]));

        self::assertSame(
            [[$entry->requireId(), $first->requireId()], [$entry->requireId(), $second->requireId()]],
            $this->findLabelRows($this->work),
        );
    }

    public function testTwoRulesWithDifferentLabelsBothCount(): void
    {
        $this->subscribe($this->alice, $this->feed);
        $later = $this->labelNamed($this->alice, 'Later');
        $setsWork = $this->persistLabelingRule($this->work);
        $setsLater = $this->persistLabelingRule($later);
        [$both, $one] = [$this->persistEntry($this->feed, 'Both'), $this->persistEntry($this->feed, 'One')];

        self::assertSame(3, $this->handler->apply([
            self::match($setsWork, $both),
            self::match($setsLater, $both),
            self::match($setsWork, $one),
        ]));

        self::assertEquals(
            [$setsWork->requireId() => 2, $setsLater->requireId() => 1],
            $this->handler->countByRule($this->alice->requireId()),
        );
    }

    public function testCountByRuleLeavesOutHandLabelsAndOtherUsers(): void
    {
        $bob = $this->user('bob@example.com');
        $this->subscribe($this->alice, $this->feed);
        $this->subscribe($bob, $this->feed);
        $rule = $this->persistLabelingRule($this->work);
        $this->attachLabel($this->work, $this->persistEntry($this->feed, 'By hand'));
        $byRule = $this->persistEntry($this->feed, 'By rule');
        $this->handler->apply([self::match($rule, $byRule)]);
        $this->attachLabel($this->labelNamed($bob, 'Work'), $byRule);

        self::assertSame([$rule->requireId() => 1], $this->handler->countByRule($this->alice->requireId()));
        self::assertSame([], $this->handler->countByRule($bob->requireId()));
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testCountByRuleCountsAnArticleInTwoFeedsOnce(\Closure $persistCopies): void
    {
        [$entry, $copy] = $persistCopies($this);
        $rule = $this->persistLabelingRule($this->work);
        $this->handler->apply(self::matchAll($rule, [$entry, $copy]));

        self::assertSame([$rule->requireId() => 1], $this->handler->countByRule($this->alice->requireId()));
    }

    #[TestWith([0, 1])]
    #[TestWith([1, 0])]
    public function testCountByRuleCountsAnArticleWhoseOtherCopyIsLabelledByHand(int $byHand, int $byRule): void
    {
        $copies = $this->persistItemCopies($this->alice);
        $rule = $this->persistLabelingRule($this->work);
        $this->attachLabel($this->work, $copies[$byHand]);
        $this->attachLabelByRule($this->work, $copies[$byRule], $rule);

        self::assertSame([$rule->requireId() => 1], $this->handler->countByRule($this->alice->requireId()));
    }

    public function testCountByRuleCountsAnArticleForEachRuleThatLabelledACopy(): void
    {
        [$entry, $copy] = $this->persistItemCopies($this->alice);
        $first = $this->persistLabelingRule($this->work, 'tablet');
        $second = $this->persistLabelingRule($this->work, 'phone');
        $this->attachLabelByRule($this->work, $entry, $first);
        $this->attachLabelByRule($this->work, $copy, $second);

        self::assertEquals(
            [$first->requireId() => 1, $second->requireId() => 1],
            $this->handler->countByRule($this->alice->requireId()),
        );
    }

    public function testCountByRuleCountsAPostForEachRuleThatMatchedIt(): void
    {
        $this->subscribe($this->alice, $this->feed);
        $first = $this->persistLabelingRule($this->work, 'tablet');
        $second = $this->persistLabelingRule($this->work, 'phone');
        $entry = $this->persistEntry($this->feed, 'A tablet and a phone');
        $this->handler->apply([self::match($first, $entry), self::match($second, $entry)]);

        self::assertEquals(
            [$first->requireId() => 1, $second->requireId() => 1],
            $this->handler->countByRule($this->alice->requireId()),
        );
    }

    public function testCountByRuleCountsAMatchedPostLabelledByHand(): void
    {
        $this->subscribe($this->alice, $this->feed);
        $rule = $this->persistLabelingRule($this->work);
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $this->attachLabel($this->work, $entry);
        $this->handler->apply([self::match($rule, $entry)]);

        self::assertSame([$rule->requireId() => 1], $this->handler->countByRule($this->alice->requireId()));
    }

    /** Two of its three posts carry a second rule: they must not count twice towards the folder that caps the first. */
    public function testCountByRuleCapsByTheFolderWhateverOtherRulesMatched(): void
    {
        $url = 'https://article.example/chain';
        $first = $this->persistInNewFeed($this->alice, 'https://copies.example/chain-a.xml', $url);
        $middle = $this->persistInNewFeed($this->alice, 'https://copies.example/chain-b.xml', $url);
        $last = $this->persistInNewFeed($this->alice, 'https://copies.example/chain-c.xml', null);
        $last->linkTo(LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $middle,
            CanonicalItemKind::Mastodon,
            'mastodon:labelled-chain',
        ));
        $rule = $this->persistLabelingRule($this->work, 'both ends');
        $other = $this->persistLabelingRule($this->work, 'both ends too');
        $this->attachLabel($this->work, $middle);
        $this->attachLabelByRule($this->work, $first, $rule);
        $this->attachLabelByRule($this->work, $last, $rule);
        $this->storeMatchRow($other, $first);
        $this->storeMatchRow($other, $last);

        self::assertEquals(
            [$rule->requireId() => 1, $other->requireId() => 1],
            $this->handler->countByRule($this->alice->requireId()),
        );
    }

    public function testCountByRuleIgnoresTheRulesOfOtherLabelsAndReaders(): void
    {
        $this->subscribe($this->alice, $this->feed);
        $bob = $this->user('bob@example.com');
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $work = $this->persistLabelingRule($this->work);
        $later = $this->persistLabelingRule($this->labelNamed($this->alice, 'Later'));
        $bobs = $this->persistLabelingRule($this->labelNamed($bob, 'Work'));
        $this->handler->apply([self::match($work, $entry), self::match($later, $entry), self::match($bobs, $entry)]);

        self::assertEquals(
            [$work->requireId() => 1, $later->requireId() => 1],
            $this->handler->countByRule($this->alice->requireId()),
        );
    }

    public function testCountByRuleLeavesOutWhatTheFolderDoesNotList(): void
    {
        $this->subscribe($this->alice, $this->feed);
        $rule = $this->persistLabelingRule($this->work);
        $muted = $this->persistEntry($this->feed, 'Muted');
        $followUp = $this->persistEntry($this->feed, 'Follow-up');
        $followUp->setParent($this->persistEntry($this->feed, 'Root'));
        $unfollowed = $this->persistEntry($this->persistFeed('https://example.com/unfollowed.xml'), 'Unfollowed');
        $this->muteEntry($this->alice, $muted, $this->persistRule($this->alice, RuleConditionKind::Words, 'muted'));
        foreach ([$muted, $followUp, $unfollowed] as $entry) {
            $this->attachLabelByRule($this->work, $entry, $rule);
        }

        self::assertSame([], $this->handler->countByRule($this->alice->requireId()));
    }

    public function testCountByRuleReadsTheLabelledPostsOnce(): void
    {
        [$entry, $copy] = $this->persistItemCopies($this->alice);
        $this->handler->apply(self::matchAll($this->persistLabelingRule($this->work), [$entry, $copy]));
        $recorder = $this->recorder();

        $this->handler->countByRule($this->alice->requireId());

        self::assertCount(1, $recorder->queries());
    }

    /** The lists fold the last copy under the middle one, though the rule labelled only the first and the last. */
    public function testCountByRuleNeverExceedsTheFolder(): void
    {
        $url = 'https://article.example/chain';
        $first = $this->persistInNewFeed($this->alice, 'https://copies.example/chain-a.xml', $url);
        $middle = $this->persistInNewFeed($this->alice, 'https://copies.example/chain-b.xml', $url);
        $last = $this->persistInNewFeed($this->alice, 'https://copies.example/chain-c.xml', null);
        $last->linkTo(LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $middle,
            CanonicalItemKind::Mastodon,
            'mastodon:labelled-chain',
        ));
        $rule = $this->persistLabelingRule($this->work);
        $this->attachLabelByRule($this->work, $first, $rule);
        $this->attachLabel($this->work, $middle);
        $this->attachLabelByRule($this->work, $last, $rule);

        self::assertSame([$rule->requireId() => 1], $this->handler->countByRule($this->alice->requireId()));
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testApplySkipsAPostTheUserTookTheLabelOff(\Closure $persistCopies): void
    {
        [$entry, $copy] = $persistCopies($this);
        $later = $this->labelNamed($this->alice, 'Later');
        $setsWork = $this->persistLabelingRule($this->work);
        $setsLater = $this->persistLabelingRule($later);
        $this->markTakenOff($this->work, $entry);

        self::assertSame(1, $this->handler->apply([
            self::match($setsWork, $entry),
            self::match($setsWork, $copy),
            self::match($setsLater, $copy),
        ]));

        self::assertSame([], $this->findLabelRows($this->work));
        self::assertSame([[$copy->requireId(), $setsLater->requireId()]], $this->findLabelRows($later));
    }

    /** @return iterable<string, array{\Closure(self): array{Entry, Entry}}> */
    public static function waysToBeACopy(): iterable
    {
        yield 'one item' => [static fn (self $test): array => $test->persistItemCopies($test->alice)];
        yield 'one address' => [static fn (self $test): array => $test->persistAddressCopies($test->alice)];
        yield 'one cross-post' => [static fn (self $test): array => $test->persistCrossPosts($test->alice)];
    }

    public function testApplySkipsAPostWithoutACopyTheUserTookTheLabelOff(): void
    {
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $this->markTakenOff($this->work, $entry);
        $first = $this->persistLabelingRule($this->work, 'tablet');
        $second = $this->persistLabelingRule($this->work, 'a');

        self::assertSame(0, $this->handler->apply([self::match($first, $entry), self::match($second, $entry)]));

        self::assertSame([], $this->findLabelRows($this->work));
        self::assertSame([], $this->findMatchRows($this->work));
    }

    public function testALabelTakenOffAfterTheMatchingStaysOff(): void
    {
        [$entry] = $this->persistItemCopies($this->alice);
        $match = self::match($this->persistLabelingRule($this->work), $entry);
        $this->recorder()->interruptBefore(
            'INTO entry_label_rule (',
            function () use ($entry): void {
                $this->labeling()->detach($this->work, $entry);
            },
        );

        self::assertSame(0, $this->handler->apply([$match]));

        self::assertSame([], $this->findLabelRows($this->work));
    }

    public function testARuleThatWentOrChangedItsLabelMeanwhileAddsNothing(): void
    {
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $gone = $this->persistLabelingRule($this->work, 'gone');
        $changed = $this->persistLabelingRule($this->work, 'changed');
        $matches = [self::match($gone, $entry), self::match($changed, $entry)];
        $later = $this->labelNamed($this->alice, 'Later');
        $this->entityManager->getConnection()->delete('rule', ['id' => $gone->requireId()]);
        $this->entityManager->getConnection()->update(
            'rule',
            ['label_id' => $later->requireId(), 'action_target_id' => $later->requireId()],
            ['id' => $changed->requireId()],
        );

        self::assertSame(0, $this->handler->apply($matches));

        self::assertSame([], $this->findLabelRows($this->work));
        self::assertSame([], $this->findLabelRows($later));
    }

    #[DataProvider('changesOfTheDefinition')]
    public function testAMatchOfADefinitionThatChangedMeanwhileIsNotStored(
        RuleConditionModel $condition,
        RuleAction $action,
    ): void {
        $this->subscribe($this->alice, $this->feed);
        $rule = $this->persistLabelingRule($this->work, 'tablet');
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $labelId = RuleAction::Label === $action ? $this->work->requireId() : null;

        $this->matchWhileTheRuleChanges(
            $entry,
            $rule,
            new RuleDefinitionModel($condition, $action, $labelId),
            'INTO entry_label_rule (',
        );
        self::assertSame([], $this->findLabelRows($this->work));

        $this->finishBackfills();
        self::assertSame([], $this->findLabelRows($this->work));
        self::assertSame(
            RuleAction::Mute === $action
                ? [[$this->alice->requireId(), $entry->requireId(), $rule->requireId()]]
                : [],
            $this->findMutedRows(),
        );
    }

    /** @return iterable<string, array{RuleConditionModel, RuleAction}> */
    public static function changesOfTheDefinition(): iterable
    {
        yield 'term' => [new RuleConditionModel(RuleConditionKind::Words, 'phone'), RuleAction::Label];
        yield 'kind' => [new RuleConditionModel(RuleConditionKind::Title, 'tablet'), RuleAction::Label];
        yield 'action' => [new RuleConditionModel(RuleConditionKind::Words, 'tablet'), RuleAction::Mute];
    }

    public function testAMatchInAFeedTheRuleDroppedMeanwhileIsNotStored(): void
    {
        $this->subscribe($this->alice, $this->feed);
        $kept = $this->subscribe($this->alice, $this->persistFeed('https://example.com/other.xml'));
        $rule = $this->persistLabelingRule($this->work, 'tablet');

        $this->matchWhileTheRuleIsRestricted(
            $this->persistEntry($this->feed, 'A tablet'),
            $rule,
            $kept,
            'INTO entry_label_rule (',
        );

        self::assertSame([], $this->findLabelRows($this->work));
    }

    public function testARuleOnChosenFeedsLabelsThePostsInThem(): void
    {
        $other = $this->persistFeed('https://example.com/other.xml');
        $this->subscribe($this->alice, $other);
        $rule = $this->persistLabelingRule($this->work, 'tablet');
        $rule->restrictToSubscriptions([$this->subscribe($this->alice, $this->feed)]);
        $this->entityManager->flush();
        $chosen = $this->persistEntry($this->feed, 'A tablet');

        self::assertSame(1, $this->handler->apply([
            self::match($rule, $chosen),
            self::match($rule, $this->persistEntry($other, 'Another tablet')),
        ]));

        self::assertSame([[$chosen->requireId(), $rule->requireId()]], $this->findLabelRows($this->work));
    }

    public function testAPostWhoseMatchesFallIntoTwoStatementsKeepsBothRules(): void
    {
        $first = $this->persistLabelingRule($this->work, 'tablet');
        $second = $this->persistLabelingRule($this->work, '(g+)');
        $entries = $this->persistMany(250);
        $matches = [self::match($first, $this->persistEntry($this->feed, 'Shifts the rest by one'))];
        foreach ($entries as $entry) {
            array_push($matches, self::match($first, $entry), self::match($second, $entry));
        }

        self::assertSame(501, $this->handler->apply($matches));

        self::assertEquals(
            [$first->requireId() => 251, $second->requireId() => 250],
            array_count_values(array_column($this->findMatchRows($this->work), 1)),
        );
    }

    public function testFiveHundredMatchesTakeFiveStatements(): void
    {
        $rule = $this->persistLabelingRule($this->work);
        $matches = self::matchAll($rule, $this->persistMany(500));
        $recorder = $this->recorder();

        self::assertSame(500, $this->handler->apply($matches));

        self::assertCount(5, $recorder->queries());
    }

    /** Read by another index, the rule would be locked in the other order than RuleEditor locks it: a deadlock. */
    public function testMySqlReadsTheRulesByTheirPrimaryKey(): void
    {
        $this->skipUnlessMySql();
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $match = self::match($this->persistLabelingRule($this->work), $entry);
        $recorder = $this->recorder();

        $this->handler->apply([$match]);

        foreach (
            [
                'INTO entry_label_rule (rule_id, entry_id) SELECT rule.id, entry.id',
                'INTO entry_label (label_id, entry_id, labeled_at, by_hand)'
                    . ' SELECT rule.label_id, entry.id, entry.effective_date, 0',
            ] as $insert
        ) {
            self::assertCount(1, $recorder->queriesMatching($insert . ' FROM rule FORCE INDEX (PRIMARY)'));
        }
    }

    /** Two rules of one label removed at once would each delete its own matches first and then wait for the other's. */
    public function testMySqlLocksTheMatchesOfAllRulesBeforeOneTakesItsOwnBack(): void
    {
        $this->skipUnlessMySql();
        $rule = $this->persistLabelingRule($this->work);
        $this->handler->apply([self::match($rule, $this->persistEntry($this->feed, 'A tablet'))]);
        $recorder = $this->recorder();

        $this->withdraw($rule);

        $isLock = static fn (string $sql): bool => str_ends_with($sql, ' FOR UPDATE');
        self::assertSame(
            [true, false, false],
            array_map($isLock, array_values(array_filter(
                $recorder->queries(),
                static fn (string $sql): bool => $isLock($sql) || str_starts_with($sql, 'DELETE FROM entry_label'),
            ))),
        );
    }

    public function testWithdrawTakesOnlyTheRulesOwnLabels(): void
    {
        $rule = $this->persistLabelingRule($this->work, 'tablet');
        $otherRule = $this->persistLabelingRule($this->work, 'phone');
        [$own, $newerOwn] = [$this->persistEntry($this->feed, 'Own'), $this->persistEntry($this->feed, 'Newer own')];
        [$byOther, $byHand] = [$this->persistEntry($this->feed, 'Other'), $this->persistEntry($this->feed, 'Hand')];
        $this->attachLabelByRule($this->work, $newerOwn, $rule);
        $this->attachLabelByRule($this->work, $own, $rule);
        $this->attachLabelByRule($this->work, $byOther, $otherRule);
        $this->attachLabel($this->work, $byHand);

        self::assertSame(
            [$own->requireId(), $newerOwn->requireId()],
            $this->withdraw($rule),
        );

        self::assertSame(
            [[$byOther->requireId(), $otherRule->requireId()], [$byHand->requireId(), null]],
            $this->findLabelRows($this->work),
        );
    }

    public function testWithdrawKeepsPostsInTheKeptFeeds(): void
    {
        $rule = $this->persistLabelingRule($this->work);
        $kept = $this->persistEntry($this->feed, 'Kept');
        $dropped = $this->persistEntry($this->persistFeed('https://example.com/other.xml'), 'Dropped');
        $this->attachLabelByRule($this->work, $kept, $rule);
        $this->attachLabelByRule($this->work, $dropped, $rule);

        self::assertSame(
            [$dropped->requireId()],
            $this->withdraw($rule, [$this->feed->requireId()]),
        );

        self::assertSame([[$kept->requireId(), $rule->requireId()]], $this->findLabelRows($this->work));
    }

    public function testWithdrawTakesBackMorePostsThanOneDeleteTakes(): void
    {
        $rule = $this->persistLabelingRule($this->work);
        $this->handler->apply(self::matchAll($rule, $this->persistMany(501)));

        self::assertCount(501, $this->withdraw($rule));

        self::assertSame([], $this->findLabelRows($this->work));
    }

    public function testForgetEntriesAndForgetFeedsLeaveHandLabels(): void
    {
        $bobsLabel = $this->labelNamed($this->user('bob@example.com'), 'Work');
        $elsewhere = $this->persistEntry($this->persistFeed('https://example.com/other.xml'), 'Elsewhere');
        [$rewritten, $inFeed] = [$this->persistEntry($this->feed, 'New'), $this->persistEntry($this->feed, 'Old')];
        $byHand = $this->persistEntry($this->feed, 'By hand');
        $alicesRule = $this->persistLabelingRule($this->work);
        $bobsRule = $this->persistLabelingRule($bobsLabel);
        foreach ([$rewritten, $inFeed, $elsewhere] as $entry) {
            $this->attachLabelByRule($this->work, $entry, $alicesRule);
            $this->attachLabelByRule($bobsLabel, $entry, $bobsRule);
        }
        $this->attachLabel($this->work, $byHand);

        $this->handler->forgetEntries([$rewritten->requireId(), $byHand->requireId()]);
        $this->handler->forgetFeeds($this->alice->requireId(), [$this->feed->requireId()]);

        self::assertSame(
            [[$elsewhere->requireId(), $alicesRule->requireId()], [$byHand->requireId(), null]],
            $this->findLabelRows($this->work),
        );
        self::assertSame(
            [[$elsewhere->requireId(), $bobsRule->requireId()], [$inFeed->requireId(), $bobsRule->requireId()]],
            $this->findLabelRows($bobsLabel),
        );
    }

    /**
     * @param list<int> $keptFeedIds
     *
     * @return list<int>
     */
    private function withdraw(Rule $rule, array $keptFeedIds = []): array
    {
        return $this->entityManager->wrapInTransaction(
            fn (): array => $this->handler->withdraw($rule->requireId(), $keptFeedIds),
        );
    }

    /** @return list<Entry> */
    private function persistMany(int $count): array
    {
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        $entries = [];
        for ($index = 0; $index < $count; ++$index) {
            $entry = new Entry($this->feed, 'bulk-' . $index, null, 'Bulk', $published, $published);
            $this->entityManager->persist($entry);
            $entries[] = $entry;
        }
        $this->entityManager->flush();

        return $entries;
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<RuleMatchModel>
     */
    private static function matchAll(Rule $rule, array $entries): array
    {
        return array_map(static fn (Entry $entry): RuleMatchModel => self::match($rule, $entry), $entries);
    }

    private static function match(Rule $rule, Entry $entry): RuleMatchModel
    {
        return new RuleMatchModel(RuleModel::fromRule($rule, null), $entry->requireId());
    }

    private function labeling(): EntryLabeling
    {
        $labeling = self::getContainer()->get(EntryLabeling::class);
        self::assertInstanceOf(EntryLabeling::class, $labeling);

        return $labeling;
    }

    private function recorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }
}
