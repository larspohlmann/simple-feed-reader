<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\Exception\RecordNotFoundException;
use App\Repository\LabelRepository;
use App\Repository\MutedEntryRepository;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleDigestRepository;
use App\Repository\RuleRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleLimitReachedException;
use App\Service\Library\Rule\Exception\RuleNotAHandleException;
use App\Service\Library\Rule\Exception\RuleTakenException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Exception\RuleUnknownFeedException;
use App\Service\Library\Rule\Exception\RuleUnknownLabelException;
use App\Service\Library\Rule\Factory\RuleFactory;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleFeedsModel;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\Rule\RuleLock;
use App\Service\Library\Rule\RuleMatcher;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\RuleLockProbe;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SimulatedFailure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;

final class RuleEditorTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use SeedsUsers;

    private const string MARKED_AT = '2026-01-01 00:00:00';

    private RuleEditor $editor;
    private RuleMatcher $matcher;
    private MutedEntryRepository $mutedEntries;
    private User $user;
    private Feed $feed;
    private Feed $otherFeed;
    private Subscription $subscription;
    private Subscription $otherSubscription;

    protected function setUp(): void
    {
        parent::setUp();

        $clock = new MockClock('2026-11-29 12:00:00');
        $this->matcher = ArrivedEntriesWiring::buildMatcher($this->entityManager, $clock);
        $rules = $this->entityManager->getRepository(Rule::class);
        $mutedEntries = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(RuleRepository::class, $rules);
        self::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);
        $subscriptions = $this->entityManager->getRepository(Subscription::class);
        self::assertInstanceOf(SubscriptionRepository::class, $subscriptions);
        $labels = $this->entityManager->getRepository(Label::class);
        self::assertInstanceOf(LabelRepository::class, $labels);
        $this->mutedEntries = $mutedEntries;
        $this->editor = new RuleEditor(
            $rules,
            new RuleCandidateRepository($this->entityManager),
            $subscriptions,
            new RuleFactory($labels, new NaiveUtcClock($clock)),
            $this->matcher,
            ArrivedEntriesWiring::buildRuleActions($this->entityManager, $clock),
            new RuleLock($this->locks()),
            $this->entityManager,
        );
        $this->user = $this->user('muter@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->otherFeed = $this->persistFeed('https://example.com/other.xml');
        $this->subscription = $this->subscribe($this->user, $this->feed);
        $this->otherSubscription = $this->subscribe($this->user, $this->otherFeed);
    }

    public function testAddStoresTheNormalizedTermAndAWaitingBackfill(): void
    {
        $rule = $this->addOnAllFeeds(RuleConditionKind::Words, '  FC   Bayern ');

        self::assertNotNull($rule->getId());
        self::assertSame('FC   Bayern', $rule->getTerm());
        self::assertSame('fc bayern', $rule->getNormalizedTerm());
        self::assertBackfillStartsOver($rule);
    }

    public function testAddStoresTheAction(): void
    {
        $rule = $this->reload($this->addOnAllFeeds(RuleConditionKind::Words, 'Bayern'));

        self::assertSame(RuleAction::Mute, $rule->getAction());
    }

    public function testANewRuleBrokenOffWhileItIsStoredIsNotThere(): void
    {
        $this->queryRecorder()->failQueriesMatching('INTO rule_subscription');

        try {
            $this->editor->add(
                $this->user,
                self::toMute(RuleConditionKind::Words, 'tablet'),
                $this->only($this->subscription),
            );
            self::fail('The write did not fail.');
        } catch (SimulatedFailure) {
        }

        self::assertSame([], $this->findRuleIds());
    }

    public function testAddRefusesADuplicateWhateverItsCase(): void
    {
        $this->addOnAllFeeds(RuleConditionKind::Words, 'Bayern');

        $this->expectException(RuleTakenException::class);

        $this->addOnAllFeeds(RuleConditionKind::Words, 'bayern');
    }

    public function testARacingDuplicateThatReachesTheUniqueKeyIsTaken(): void
    {
        $connection = $this->entityManager->getConnection();
        $userId = $this->user->requireId();
        $this->entityManager->getEventManager()->addEventListener(
            Events::prePersist,
            new class ($connection, $userId) {
                public function __construct(
                    private readonly Connection $connection,
                    private readonly int $userId,
                ) {
                }

                public function prePersist(PrePersistEventArgs $event): void
                {
                    if (!$event->getObject() instanceof Rule) {
                        return;
                    }
                    $this->connection->executeStatement(
                        'INSERT INTO rule (user_id, kind, term, normalized_term, created_at,'
                        . ' matched_up_to_entry_id, backfill_ceiling_entry_id)'
                        . " VALUES (:user, 'words', 'Racer', 'racer', '2026-11-29 12:00:00', 0, 0)",
                        ['user' => $this->userId],
                    );
                }
            },
        );

        $this->expectException(RuleTakenException::class);

        $this->addOnAllFeeds(RuleConditionKind::Words, 'Racer');
    }

    public function testTheSameTextIsNoDuplicateUnderTheOtherKind(): void
    {
        $this->addOnAllFeeds(RuleConditionKind::Words, 'troll');

        $rule = $this->addOnAllFeeds(RuleConditionKind::Account, 'troll');

        self::assertSame(RuleConditionKind::Account, $rule->getKind());
    }

    public function testAddRefusesTheHundredAndFirstRule(): void
    {
        for ($index = 1; $index < RuleEditor::RULES_PER_USER; $index++) {
            $this->persistRule($this->user, RuleConditionKind::Words, 'term ' . $index);
        }
        $this->addOnAllFeeds(RuleConditionKind::Words, 'the hundredth');

        $this->expectException(RuleLimitReachedException::class);

        $this->addOnAllFeeds(RuleConditionKind::Words, 'one too many');
    }

    public function testAddRefusesAnAccountRuleThatIsNoHandle(): void
    {
        $this->expectException(RuleNotAHandleException::class);

        $this->addOnAllFeeds(RuleConditionKind::Account, 'did:plc:x');
    }

    public function testAddRefusesABlankTerm(): void
    {
        $this->expectException(InvalidRuleException::class);

        $this->addOnAllFeeds(RuleConditionKind::Words, '   ');
    }

    public function testAddAcceptsATermAtTheLengthLimit(): void
    {
        $text = str_repeat('ü', Rule::TERM_MAX_LENGTH);

        $rule = $this->addOnAllFeeds(RuleConditionKind::Words, $text);

        self::assertSame($text, $rule->getTerm());
    }

    public function testAddRefusesATermOverTheLengthLimit(): void
    {
        $this->expectException(InvalidRuleException::class);

        $this->addOnAllFeeds(RuleConditionKind::Words, str_repeat('ü', Rule::TERM_MAX_LENGTH + 1));
    }

    public function testRemovingOneOfTwoMatchingRulesKeepsTheEntryMutedByTheOther(): void
    {
        $first = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->remove($first);

        $reasons = $this->mutedEntries->findReasonsForUser($this->user->requireId(), [$entry->requireId()]);
        self::assertSame(
            ['tablet'],
            array_map(static fn (RuleConditionModel $reason): string => $reason->term, array_values($reasons)),
        );
    }

    public function testRemovingTheLastRuleReadsNoEntryToMatchAgain(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->matcher->matchArrived([$this->persistEntry($this->feed, '(g+) tablet')]);
        $recorder = $this->queryRecorder();

        $this->editor->remove($rule);

        self::assertSame([], $recorder->queriesMatching('FROM entry '));
    }

    public function testRemovingALabelRuleMatchesNoPostAgain(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $removed = $this->persistLabelingRule($label, 'tablet');
        $other = $this->persistLabelingRule($label, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);
        $recorder = $this->queryRecorder();

        $this->editor->remove($removed);

        self::assertSame([], $recorder->queriesMatching('FROM entry '));
        self::assertSame([[$entry->requireId(), $other->requireId()]], $this->findLabelRows($label));
    }

    public function testRemovingARuleCanLeaveItsLabels(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($label, 'tablet');
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $this->matcher->matchArrived([$entry]);
        $recorder = $this->queryRecorder();

        $this->editor->removeKeepingLabels($rule);

        self::assertSame([], $recorder->queriesMatching('FROM entry '));
        self::assertSame([[$entry->requireId(), null]], $this->findLabelRows($label));
        self::assertSame([], $this->findRuleIds());
    }

    public function testAnEditedLabelRuleMatchesItsOldPostsAtOnce(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($label, 'tablet');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->change($rule, self::toLabel($label, '(g+)'), $this->onAllFeeds());

        self::assertSame([[$entry->requireId(), $rule->requireId()]], $this->findLabelRows($label));
    }

    /** @param \Closure(self): Rule $persistRemoved */
    #[DataProvider('rulesNoOtherRuleActsLike')]
    public function testRemovingARuleReadsNoEntryWhenNoOtherRuleDoesTheSame(\Closure $persistRemoved): void
    {
        $removed = $persistRemoved($this);
        $this->persistLabelingRule($this->labelNamed($this->user, 'Later'), 'tablet');
        $this->matcher->matchArrived([$this->persistEntry($this->feed, 'A tablet')]);
        $recorder = $this->queryRecorder();

        $this->editor->remove($removed);

        self::assertSame([], $recorder->queriesMatching('FROM entry '));
    }

    public function testDroppingAFeedReadsNoPostWhenNoOtherRuleDoesTheSame(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->persistLabelingRule($this->labelNamed($this->user, 'Later'), '(g+)');
        $posts = $this->persistMatchingPosts();
        $this->matcher->matchArrived($posts);
        $recorder = $this->queryRecorder();

        $this->changeFeeds($rule, $this->only($this->subscription));

        self::assertSame([], $recorder->queriesMatching('FROM entry e0_ '));
        self::assertSame([$posts[0]->requireId() => '(g+)'], $this->findReasons(...$posts));
    }

    /** @return iterable<string, array{\Closure(self): Rule}> */
    public static function rulesNoOtherRuleActsLike(): iterable
    {
        yield 'a mute' => [
            static fn (self $test): Rule => $test->persistRule($test->user, RuleConditionKind::Words, 'tablet'),
        ];
        yield 'another label' => [
            static fn (self $test): Rule
                => $test->persistLabelingRule($test->labelNamed($test->user, 'Work'), 'tablet'),
        ];
    }

    public function testRemovingTheOnlyRuleUnmutes(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $ruleId = $rule->requireId();
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->remove($rule);

        self::assertSame([], $this->mutedEntries->findReasonsForUser($this->user->requireId(), [$entry->requireId()]));
        self::assertNull($this->entityManager->getRepository(Rule::class)->find($ruleId));
    }

    public function testRemovingARuleLeavesThePostHiddenUnderTheOtherMatchingRule(): void
    {
        $removed = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');
        $matchedByBoth = $this->persistEntry($this->feed, '(g+) tablet');
        $matchedByTheRemoved = $this->persistEntry($this->feed, '(g+) phone');
        $this->matcher->matchArrived([$matchedByBoth, $matchedByTheRemoved]);

        $this->editor->remove($removed);

        self::assertSame(
            [$matchedByBoth->requireId() => 'tablet'],
            $this->findReasons($matchedByBoth, $matchedByTheRemoved),
        );
    }

    public function testAMuteRemovedKeepingLabelsHandsItsPostsToTheOtherMute(): void
    {
        $removed = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');
        $matchedByBoth = $this->persistEntry($this->feed, '(g+) tablet');
        $matchedByTheRemoved = $this->persistEntry($this->feed, '(g+) phone');
        $this->matcher->matchArrived([$matchedByBoth, $matchedByTheRemoved]);

        $this->editor->removeKeepingLabels($removed);

        self::assertSame(
            [$matchedByBoth->requireId() => 'tablet'],
            $this->findReasons($matchedByBoth, $matchedByTheRemoved),
        );
    }

    public function testARemovalUndoesWhatTheRuleDoesAsItIsStored(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');
        $other = $this->persistLabelingRule($label, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->entityManager->getConnection()->update(
            'rule',
            ['action' => 'label', 'label_id' => $label->requireId(), 'action_target_id' => $label->requireId()],
            ['id' => $rule->requireId()],
        );
        $this->matcher->matchArrived([$entry]);
        self::assertSame(RuleAction::Mute, $rule->getAction());

        $this->editor->remove($rule);

        self::assertSame([[$entry->requireId(), $other->requireId()]], $this->findLabelRows($label));
    }

    public function testARuleThatWentMeanwhileCountsAsRemoved(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');
        $this->entityManager->getConnection()->delete('rule', ['id' => $rule->requireId()]);
        $recorder = $this->queryRecorder();

        $this->editor->remove($rule);

        self::assertSame([], $recorder->queriesMatching('DELETE FROM rule '));
    }

    public function testRemovingTheRulesOfALabelReadsNoPostToMatchAgain(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $kept = $this->persistLabelingRule($this->labelNamed($this->user, 'Later'), 'tablet');
        $this->persistLabelingRule($label, 'tablet');
        $this->persistLabelingRule($label, '(g+)');
        $this->matcher->matchArrived([$this->persistEntry($this->feed, '(g+) tablet')]);
        $recorder = $this->queryRecorder();

        $this->editor->removeAllForLabel($label);

        self::assertSame([], $recorder->queriesMatching('FROM entry '));
        self::assertSame([], $this->findLabelRows($label));
        self::assertSame([$kept->requireId()], $this->findRuleIds());
    }

    public function testRemovingTheRulesOfALabelSkipsOneThatWentOrSetsAnotherByNow(): void
    {
        [$label, $later] = [$this->labelNamed($this->user, 'Work'), $this->labelNamed($this->user, 'Later')];
        $this->persistLabelingRule($label, 'first');
        $gone = $this->persistLabelingRule($label, 'gone')->requireId();
        $moved = $this->persistLabelingRule($label, 'moved')->requireId();
        $laterId = $later->requireId();
        $this->queryRecorder()->interruptBefore('DELETE FROM rule ', function () use ($gone, $moved, $laterId): void {
            $connection = $this->entityManager->getConnection();
            $connection->delete('rule', ['id' => $gone]);
            $connection->update('rule', ['label_id' => $laterId, 'action_target_id' => $laterId], ['id' => $moved]);
        });

        $this->editor->removeAllForLabel($label);

        self::assertSame([$moved], $this->findRuleIds());
    }

    public function testRemovalHoldsTheRulesLockUntilTheDeletionIsStored(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->matcher->matchArrived([$this->persistEntry($this->feed, '(g+) tablet')]);
        $probe = new RuleLockProbe($this->locks(), $rule->requireId());
        $this->entityManager->getEventManager()->addEventListener(Events::onFlush, $probe);

        $this->editor->remove($rule);

        self::assertSame([false], array_unique($probe->freeAtFlushes()));
        self::assertTrue($probe->isFree());
    }

    public function testASliceGivesWayToARemoval(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $ruleId = $rule->requireId();
        $hasSliceRun = null;
        $this->queryRecorder()->interruptBefore('DELETE FROM rule ', function () use ($ruleId, &$hasSliceRun): void {
            $hasSliceRun = new RuleLock($this->locks())->runSlice($ruleId, static fn (): bool => true) ?? false;
        });

        $this->editor->remove($rule);

        self::assertFalse($hasSliceRun);
    }

    public function testTheRowOfAPostHiddenJustBeforeItsRuleIsDeletedGoesByTheCascade(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $hidden = $this->persistEntry($this->feed, '(g+) tablet');
        $arriving = $this->persistEntry($this->feed, '(g+) phone');
        $this->matcher->matchArrived([$hidden]);
        $this->queryRecorder()->interruptBefore('DELETE FROM rule ', function () use ($arriving): void {
            self::assertCount(1, $this->matcher->matchArrived([$arriving]));
        });

        $this->editor->remove($rule);

        self::assertSame(0, $this->entityManager->getRepository(MutedEntry::class)->count([]));
    }

    public function testRemovingLocksTheRuleBeforeItTouchesWhatTheRuleDid(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->matcher->matchArrived([$this->persistEntry($this->feed, '(g+) tablet')]);
        $recorder = $this->queryRecorder();

        $this->editor->remove($rule);

        self::assertRuleIsLockedBeforeMutes($recorder);
    }

    public function testAFailedRemovalKeepsTheRuleAndWhatItHid(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);
        $this->queryRecorder()->failQueriesMatching('DELETE FROM rule ');

        try {
            $this->editor->remove($rule);
            self::fail('The removal did not fail.');
        } catch (SimulatedFailure) {
        }

        self::assertSame(['(g+)'], array_values($this->findReasons($entry)));
    }

    public function testAddStoresTheChosenFeeds(): void
    {
        $this->persistEntry($this->feed, '(g+) here');

        $rule = $this->reload($this->editor->add(
            $this->user,
            self::toMute(RuleConditionKind::Words, '(g+)'),
            $this->only($this->subscription),
        ));

        self::assertChosenFeeds($rule, $this->feed);
        self::assertTrue($rule->isBackfilling());
    }

    /** @param \Closure(int, int): list<int> $chooseIds from an id of the user's own and another user's */
    #[DataProvider('feedsThatAreNotAllTheUsersOwn')]
    public function testAddRefusesFeedsThatAreNotAllTheUsersOwn(\Closure $chooseIds): void
    {
        $foreign = $this->subscribe($this->user('other@example.com'), $this->otherFeed);
        $chosenIds = $chooseIds($this->subscription->requireId(), $foreign->requireId());

        try {
            $this->editor->add(
                $this->user,
                self::toMute(RuleConditionKind::Words, '(g+)'),
                new RuleFeedsModel(false, $chosenIds),
            );
            self::fail('The choice was accepted.');
        } catch (RuleUnknownFeedException) {
            $this->entityManager->flush();
        }

        self::assertSame([], $this->entityManager->getRepository(Rule::class)->findAll());
    }

    /** @param \Closure(int, int): list<int> $chooseIds from an id of the user's own and another user's */
    #[DataProvider('feedsThatAreNotAllTheUsersOwn')]
    public function testAChangeRefusesFeedsThatAreNotAllTheUsersOwn(\Closure $chooseIds): void
    {
        $foreign = $this->subscribe($this->user('other@example.com'), $this->otherFeed);
        $rule = $this->persistFinishedRuleOn($this->feed);

        $this->expectException(RuleUnknownFeedException::class);

        $this->changeFeeds(
            $rule,
            new RuleFeedsModel(false, $chooseIds($this->subscription->requireId(), $foreign->requireId())),
        );
    }

    /** @return iterable<string, array{\Closure(int, int): list<int>}> */
    public static function feedsThatAreNotAllTheUsersOwn(): iterable
    {
        yield 'foreign' => [static fn (int $ownId, int $foreignId): array => [$ownId, $foreignId]];
        yield 'unknown' => [static fn (int $ownId, int $foreignId): array => [$ownId, $foreignId + 1000]];
        yield 'repeated' => [static fn (int $ownId, int $foreignId): array => [$ownId, $ownId]];
    }

    public function testDroppingAFeedBringsItsPostsBackAtOnce(): void
    {
        [$kept, $dropped] = $this->persistMatchingPosts();
        $rule = $this->persistRestrictedRule(
            $this->user,
            RuleConditionKind::Words,
            '(g+)',
            $this->feed,
            $this->otherFeed,
        );
        $this->matcher->matchArrived([$kept, $dropped]);

        $this->changeFeeds($rule, $this->only($this->subscription));

        self::assertSame([$kept->requireId() => '(g+)'], $this->findReasons($kept, $dropped));
        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertFalse($stored->isBackfilling());
    }

    public function testDroppingAFeedBringsBackMorePostsThanOneDeleteTakes(): void
    {
        $rule = $this->persistRestrictedRule(
            $this->user,
            RuleConditionKind::Words,
            '(g+)',
            $this->feed,
            $this->otherFeed,
        );
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        for ($index = 0; $index < 501; ++$index) {
            $entry = new Entry($this->otherFeed, 'bulk-' . $index, null, '(g+)', $published, $published);
            $this->entityManager->persist($entry);
            $this->entityManager->persist(new MutedEntry($this->user, $entry, $rule, $published));
        }
        $this->entityManager->flush();

        $this->changeFeeds($rule, $this->only($this->subscription));

        self::assertSame(0, $this->entityManager->getRepository(MutedEntry::class)->count([]));
    }

    public function testEveryPostAnotherRuleMutesStaysHiddenUnderThatRule(): void
    {
        [$kept, $dropped] = $this->persistMatchingPosts();
        $alsoDropped = $this->persistEntry($this->otherFeed, '(g+) elsewhere again');
        $rule = $this->persistRestrictedRule(
            $this->user,
            RuleConditionKind::Words,
            '(g+)',
            $this->feed,
            $this->otherFeed,
        );
        $this->persistRule($this->user, RuleConditionKind::Words, 'elsewhere');
        $this->matcher->matchArrived([$kept, $dropped, $alsoDropped]);
        self::assertSame('(g+)', $this->findReasons($dropped)[$dropped->requireId()]);

        $this->changeFeeds($rule, $this->only($this->subscription));

        self::assertSame(
            [
                $kept->requireId() => '(g+)',
                $dropped->requireId() => 'elsewhere',
                $alsoDropped->requireId() => 'elsewhere',
            ],
            $this->findReasons($kept, $dropped, $alsoDropped),
        );
    }

    public function testFromAllFeedsToSomeDropsTheRest(): void
    {
        [$kept, $dropped] = $this->persistMatchingPosts();
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->matcher->matchArrived([$kept, $dropped]);

        $this->changeFeeds($rule, $this->only($this->subscription));

        self::assertSame([$kept->requireId() => '(g+)'], $this->findReasons($kept, $dropped));
        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertFalse($stored->isBackfilling());
    }

    public function testAddingAFeedMatchesItsOlderPostsInTheBackground(): void
    {
        [$kept, $added] = $this->persistMatchingPosts();
        $rule = $this->persistFinishedRuleOn($this->feed);
        $this->matcher->matchArrived([$kept, $added]);

        $this->changeFeeds($rule, $this->only($this->subscription, $this->otherSubscription));

        self::assertSame([$kept->requireId() => '(g+)'], $this->findReasons($kept, $added));
        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->feed, $this->otherFeed);
        self::assertBackfillStartsOver($stored);
    }

    public function testFromSomeFeedsToAllMatchesInTheBackground(): void
    {
        [$kept, $added] = $this->persistMatchingPosts();
        $rule = $this->persistFinishedRuleOn($this->feed);
        $this->matcher->matchArrived([$kept, $added]);

        $this->changeFeeds($rule, new RuleFeedsModel(true, []));

        self::assertSame([$kept->requireId() => '(g+)'], $this->findReasons($kept, $added));
        $stored = $this->reload($rule);
        self::assertTrue($stored->isForAllFeeds());
        self::assertSame([], $stored->getSubscriptions());
        self::assertBackfillStartsOver($stored);
    }

    public function testSwappingFeedsDropsOneAndMatchesTheOther(): void
    {
        [$dropped, $added] = $this->persistMatchingPosts();
        $rule = $this->persistFinishedRuleOn($this->feed);
        $this->matcher->matchArrived([$dropped, $added]);

        $this->changeFeeds($rule, $this->only($this->otherSubscription));

        self::assertSame([], $this->findReasons($dropped, $added));
        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->otherFeed);
        self::assertBackfillStartsOver($stored);
    }

    public function testARuleWithNoFeedLeftCanBeGivenAFeed(): void
    {
        $this->persistEntry($this->feed, '(g+) here');
        $rule = $this->persistRestrictedRule($this->user, RuleConditionKind::Words, '(g+)');

        $this->changeFeeds($rule, $this->only($this->subscription));

        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertTrue($stored->isBackfilling());
    }

    public function testARuleWithNoFeedLeftMatchesNothingAfterAnEdit(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->changeFeeds($rule, $this->only($this->subscription));
        $stillFollowed = $this->persistEntry($this->otherFeed, '(g+) elsewhere');
        $this->entityManager->remove($this->subscription);
        $this->entityManager->flush();

        self::assertSame([], $this->matcher->matchArrived([$stillFollowed]));

        self::assertSame([], $this->findReasons($stillFollowed));
        self::assertChosenFeeds($this->reload($rule));
    }

    public function testAnUnchangedChoiceDoesNothing(): void
    {
        $this->persistMatchingPosts();
        $rule = $this->persistRestrictedRule(
            $this->user,
            RuleConditionKind::Words,
            '(g+)',
            $this->feed,
            $this->otherFeed,
        );
        $recorder = $this->queryRecorder();

        $this->changeFeeds($rule, $this->only($this->otherSubscription, $this->subscription));

        self::assertSame([], $recorder->queriesMatching('DELETE FROM muted_entry'));
        self::assertFalse($this->reload($rule)->isBackfilling());
    }

    public function testAnAddedFeedRestartsABackfillThatAdvancedMeanwhile(): void
    {
        $this->persistMatchingPosts();
        $rule = $this->persistRestrictedRule($this->user, RuleConditionKind::Words, '(g+)', $this->feed);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE rule SET matched_up_to_entry_id = 1, backfill_ceiling_entry_id = 1 WHERE id = :term',
            ['term' => $rule->requireId()],
        );

        $this->changeFeeds($rule, $this->only($this->subscription, $this->otherSubscription));

        self::assertSame(0, $this->reload($rule)->getMatchedUpToEntryId());
    }

    public function testAChangeIsJudgedAgainstTheStoredFeeds(): void
    {
        $rule = $this->persistFinishedRuleOn($this->feed);
        self::assertChosenFeeds($rule, $this->feed);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE rule_subscription SET subscription_id = :other WHERE rule_id = :term',
            ['other' => $this->otherSubscription->requireId(), 'term' => $rule->requireId()],
        );

        $this->changeFeeds($rule, $this->only($this->subscription));

        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertBackfillStartsOver($stored);
    }

    public function testAChangeHoldsTheRulesLockUntilTheRestartIsStored(): void
    {
        $this->persistMatchingPosts();
        $rule = $this->persistFinishedRuleOn($this->feed);
        $probe = new RuleLockProbe($this->locks(), $rule->requireId());
        $this->entityManager->getEventManager()->addEventListener([Events::postLoad, Events::onFlush], $probe);

        $this->changeFeeds($rule, $this->only($this->otherSubscription));

        self::assertSame([false], array_unique($probe->freeAtReads()));
        self::assertSame([false], array_unique($probe->freeAtFlushes()));
        self::assertTrue($probe->isFree());
    }

    public function testAFailedReMatchLeavesTheRestartStored(): void
    {
        [$dropped, $added] = $this->persistMatchingPosts();
        $rule = $this->persistFinishedRuleOn($this->feed);
        $this->persistRule($this->user, RuleConditionKind::Words, 'here');
        $this->matcher->matchArrived([$dropped, $added]);
        $this->queryRecorder()->failQueriesMatching('INTO muted_entry');

        try {
            $this->changeFeeds($rule, $this->only($this->otherSubscription));
            self::fail('The re-match did not fail.');
        } catch (SimulatedFailure) {
        }

        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->otherFeed);
        self::assertBackfillStartsOver($stored);
    }

    public function testAReplacementJoinsTheFeedsARuleAlreadyHas(): void
    {
        $rule = $this->persistRestrictedRule(
            $this->user,
            RuleConditionKind::Words,
            '(g+)',
            $this->feed,
            $this->otherFeed,
        );
        $replacementFeed = $this->persistFeed('https://example.com/replacement.xml');
        $replacement = $this->subscribe($this->user, $replacementFeed);

        $this->editor->replaceSubscription($this->subscription, $replacement);

        self::assertChosenFeeds($this->reload($rule), $this->feed, $this->otherFeed, $replacementFeed);
    }

    public function testReplacingASubscriptionLeavesRulesThatDidNotChooseItUntouched(): void
    {
        $this->persistMatchingPosts();
        $replacement = $this->subscribe($this->user, $this->persistFeed('https://example.com/replacement.xml'));
        $onOtherFeed = $this->persistFinishedRuleOn($this->otherFeed);
        $onAllFeeds = $this->persistRule($this->user, RuleConditionKind::Words, 'elsewhere');

        $this->editor->replaceSubscription($this->subscription, $replacement);

        self::assertChosenFeeds($this->reload($onOtherFeed), $this->otherFeed);
        $stored = $this->reload($onAllFeeds);
        self::assertTrue($stored->isForAllFeeds());
        self::assertSame([], $stored->getSubscriptions());
    }

    public function testChangingTheTermTakesBackTheOldResultsAndMatchesFromTheStart(): void
    {
        $old = $this->persistEntry($this->feed, 'A tablet');
        $new = $this->persistEntry($this->feed, 'A phone');
        $rule = $this->persistFinishedRule(RuleConditionKind::Words, 'tablet');
        $this->matcher->matchArrived([$old, $new]);

        $this->editor->change($rule, self::toMute(RuleConditionKind::Title, ' A  Phone '), $this->onAllFeeds());

        self::assertSame([], $this->findReasons($old, $new));
        $stored = $this->reload($rule);
        self::assertSame(RuleConditionKind::Title, $stored->getKind());
        self::assertSame('A  Phone', $stored->getTerm());
        self::assertSame('a phone', $stored->getNormalizedTerm());
        self::assertBackfillStartsOver($stored);
    }

    public function testChangingOnlyTheCaseOfTheTermIsNoDuplicateOfItself(): void
    {
        $rule = $this->persistFinishedRule(RuleConditionKind::Words, 'bayern');

        $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'Bayern'), $this->onAllFeeds());

        self::assertSame('Bayern', $this->reload($rule)->getTerm());
    }

    public function testAPostTheOldTermHidIsMatchedByTheOtherRules(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');
        $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'phone'), $this->onAllFeeds());

        self::assertSame([$entry->requireId() => '(g+)'], $this->findReasons($entry));
    }

    public function testChangingMuteToLabelShowsThePostsAndLabelsThem(): void
    {
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $rule = $this->persistFinishedRule(RuleConditionKind::Words, 'tablet');
        $this->matcher->matchArrived([$entry]);
        $label = $this->labelNamed($this->user, 'Work');

        $this->editor->change($rule, self::toLabel($label, 'tablet'), $this->onAllFeeds());

        self::assertSame([], $this->findReasons($entry));
        self::assertBackfillStartsOver($this->reload($rule));
        self::assertSame([[$entry->requireId(), $rule->requireId()]], $this->findLabelRows($label));
    }

    public function testAChangeLeavesTheRuleInTheDigest(): void
    {
        $rule = $this->persistFinishedRule(RuleConditionKind::Words, 'tablet');
        $digestRules = self::getContainer()->get(RuleDigestRepository::class);
        self::assertInstanceOf(RuleDigestRepository::class, $digestRules);
        $digestRules->changeDigestInclusion($this->user->requireId(), $rule->requireId(), true);

        $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'phone'), $this->onAllFeeds());

        self::assertTrue($this->reload($rule)->isIncludeInDigest());
    }

    public function testChangingTheLabelMovesThePostsToTheNewOne(): void
    {
        $entry = $this->persistEntry($this->feed, 'A tablet');
        [$old, $new] = [$this->labelNamed($this->user, 'Old'), $this->labelNamed($this->user, 'New')];
        $rule = $this->persistLabelingRule($old, 'tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->change($rule, self::toLabel($new, 'tablet'), $this->onAllFeeds());

        self::assertSame([], $this->findLabelRows($old));
        self::assertSame([[$entry->requireId(), $rule->requireId()]], $this->findLabelRows($new));
        self::assertSame($new->requireId(), $this->reload($rule)->getLabel()?->requireId());
    }

    public function testALabelAnotherRuleAlsoSetsStays(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $first = $this->persistLabelingRule($label, 'tablet');
        $second = $this->persistLabelingRule($label, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);
        self::assertSame(
            [[$entry->requireId(), $first->requireId()], [$entry->requireId(), $second->requireId()]],
            $this->findLabelRows($label),
        );

        $this->editor->change(
            $this->reload($first),
            self::toLabel($label, 'phone'),
            $this->onAllFeeds(),
        );

        self::assertSame([[$entry->requireId(), $second->requireId()]], $this->findLabelRows($label));
    }

    public function testChangingOnlyTheFeedsKeepsTheResultsInTheOtherFeeds(): void
    {
        [$kept, $dropped] = $this->persistMatchingPosts();
        $label = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($label, '(g+)');
        $this->matcher->matchArrived([$kept, $dropped]);
        $this->markLabelRow($label, $kept);

        $this->editor->change($rule, self::toLabel($label, '(g+)'), $this->only($this->subscription));

        self::assertSame([[$kept->requireId(), $rule->requireId()]], $this->findLabelRows($label));
        self::assertSame(self::MARKED_AT, $this->readLabeledAt($label, $kept));
        self::assertFalse($this->reload($rule)->isBackfilling());
    }

    public function testChangingTheTermAndTheFeedsTogetherMatchesTheNewFeedsOnly(): void
    {
        [$here, $elsewhere] = $this->persistMatchingPosts();
        $rule = $this->persistFinishedRuleOn($this->feed);
        $this->matcher->matchArrived([$here, $elsewhere]);

        $this->editor->change(
            $rule,
            self::toMute(RuleConditionKind::Words, 'elsewhere'),
            $this->only($this->otherSubscription),
        );

        self::assertSame([], $this->findReasons($here, $elsewhere));
        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->otherFeed);
        self::assertBackfillStartsOver($stored);
    }

    public function testChangingToAnExistingRuleIsRefused(): void
    {
        $rule = $this->persistFinishedRuleOn($this->feed);
        $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');
        $entry = $this->persistEntry($this->feed, '(g+) here');
        $this->matcher->matchArrived([$entry]);

        try {
            $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'Tablet'), $this->onAllFeeds());
            self::fail('The duplicate was accepted.');
        } catch (RuleTakenException) {
            $this->entityManager->flush();
        }

        self::assertSame([$entry->requireId() => '(g+)'], $this->findReasons($entry));
        $stored = $this->reload($rule);
        self::assertSame('(g+)', $stored->getTerm());
        self::assertChosenFeeds($stored, $this->feed);
        self::assertFalse($stored->isBackfilling());
    }

    public function testARacingDuplicateOfAChangeIsTakenAndUndoesNothing(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) here');
        $this->matcher->matchArrived([$entry]);
        $userId = $this->user->requireId();
        $this->queryRecorder()->interruptBefore('DELETE FROM muted_entry', function () use ($userId): void {
            $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO rule (user_id, kind, term, normalized_term, created_at)'
                . " VALUES (?, 'words', 'Racer', 'racer', '2026-11-29 12:00:00')",
                [$userId],
            );
        });

        try {
            $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'racer'), $this->onAllFeeds());
            self::fail('The duplicate was accepted.');
        } catch (RuleTakenException) {
        }

        self::assertSame([$entry->requireId() => '(g+)'], $this->findReasons($entry));
    }

    public function testChangingToARuleThatIsNoneIsRefusedAndUndoesNothing(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) here');
        $this->matcher->matchArrived([$entry]);

        try {
            $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'a*'), $this->onAllFeeds());
            self::fail('The vague term was accepted.');
        } catch (RuleTooVagueException) {
        }

        self::assertSame([$entry->requireId() => '(g+)'], $this->findReasons($entry));
    }

    public function testChangingARuleThatWentMeanwhileIsNotFound(): void
    {
        $rule = $this->persistFinishedRuleOn($this->feed);
        $this->entityManager->getConnection()->delete('rule', ['id' => $rule->requireId()]);

        $this->expectException(RecordNotFoundException::class);

        $this->editor->change(
            $rule,
            self::toMute(RuleConditionKind::Words, 'tablet'),
            $this->only($this->subscription, $this->otherSubscription),
        );
    }

    public function testTheSameConditionMayMuteAndSetTwoLabels(): void
    {
        [$work, $later] = [$this->labelNamed($this->user, 'Work'), $this->labelNamed($this->user, 'Later')];
        $definitions = [
            self::toMute(RuleConditionKind::Words, 'tablet'),
            self::toLabel($work, 'tablet'),
            self::toLabel($later, 'tablet'),
        ];

        $labels = array_map(
            fn (RuleDefinitionModel $definition): ?Label
                => $this->editor->add($this->user, $definition, $this->onAllFeeds())->getLabel(),
            $definitions,
        );

        self::assertSame([null, $work, $later], $labels);
        $this->expectException(RuleTakenException::class);
        $this->editor->add($this->user, self::toLabel($later, 'Tablet'), $this->onAllFeeds());
    }

    public function testAForeignLabelIsRefused(): void
    {
        $foreign = $this->labelNamed($this->user('other@example.com'), 'Work');
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');

        try {
            $this->editor->change($rule, self::toLabel($foreign, 'tablet'), $this->onAllFeeds());
            self::fail('The label was accepted.');
        } catch (RuleUnknownLabelException) {
        }
        self::assertSame(RuleAction::Mute, $this->reload($rule)->getAction());

        $this->expectException(RuleUnknownLabelException::class);
        $this->editor->add($this->user, self::toLabel($foreign, 'phone'), $this->onAllFeeds());
    }

    public function testAChangeWaitsForARunningSlice(): void
    {
        $this->persistMatchingPosts();
        $rule = $this->persistFinishedRuleOn($this->feed);
        $probe = new RuleLockProbe($this->locks(), $rule->requireId());
        $this->entityManager->getEventManager()->addEventListener([Events::postLoad, Events::onFlush], $probe);

        $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'tablet'), $this->onAllFeeds());

        self::assertSame([false], array_unique($probe->freeAtReads()));
        self::assertSame([false], array_unique($probe->freeAtFlushes()));
        self::assertTrue($probe->isFree());
    }

    public function testDroppingAFeedLocksTheRuleBeforeItTouchesWhatTheRuleDid(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->matcher->matchArrived($this->persistMatchingPosts());
        $recorder = $this->queryRecorder();

        $this->changeFeeds($rule, $this->only($this->subscription));

        self::assertRuleIsLockedBeforeMutes($recorder);
    }

    public function testANewDefinitionLocksTheRuleBeforeItTouchesWhatTheRuleDid(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');
        $this->matcher->matchArrived([$this->persistEntry($this->feed, '(g+) tablet')]);
        $recorder = $this->queryRecorder();

        $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'phone'), $this->onAllFeeds());

        self::assertRuleIsLockedBeforeMutes($recorder);
    }

    public function testARedefinitionBrokenOffLeavesTheOldRuleAndWhatItHid(): void
    {
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $rule = $this->persistFinishedRule(RuleConditionKind::Words, 'tablet');
        $this->matcher->matchArrived([$entry]);
        $this->queryRecorder()->failQueriesMatching('UPDATE rule SET');

        try {
            $this->editor->change($rule, self::toMute(RuleConditionKind::Words, 'phone'), $this->onAllFeeds());
            self::fail('The write did not fail.');
        } catch (SimulatedFailure) {
        }

        $stored = $this->reload($rule);
        self::assertSame('tablet', $stored->getTerm());
        self::assertFalse($stored->isBackfilling());
        self::assertSame([$entry->requireId() => 'tablet'], $this->findReasons($entry));
    }

    public function testAnAddedFeedBrokenOffLeavesTheOldChoice(): void
    {
        $rule = $this->persistFinishedRuleOn($this->feed);
        $this->queryRecorder()->failQueriesMatching('INTO rule_subscription');

        try {
            $this->changeFeeds($rule, $this->only($this->subscription, $this->otherSubscription));
            self::fail('The write did not fail.');
        } catch (SimulatedFailure) {
        }

        $stored = $this->reload($rule);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertFalse($stored->isBackfilling());
    }

    /** @return list<int> */
    private function findRuleIds(): array
    {
        return array_map(
            static fn (Rule $rule): int => $rule->requireId(),
            $this->entityManager->getRepository(Rule::class)->findBy([], ['id' => 'ASC']),
        );
    }

    private static function assertRuleIsLockedBeforeMutes(QueryRecorder $recorder): void
    {
        $statements = $recorder->queries();
        $locked = array_find_key(
            $statements,
            static fn (string $sql): bool => str_starts_with($sql, 'SELECT 1 FROM rule '),
        );
        $withdrawn = array_find_key($statements, static fn (string $sql): bool => str_contains($sql, 'muted_entry'));
        self::assertNotNull($locked);
        self::assertNotNull($withdrawn);
        self::assertLessThan($withdrawn, $locked);
    }

    /** Dates the row apart from the post, so that one deleted and written again shows. */
    private function markLabelRow(Label $label, Entry $entry): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry_label SET labeled_at = ? WHERE label_id = ? AND entry_id = ?',
            [self::MARKED_AT, $label->requireId(), $entry->requireId()],
        );
    }

    private function changeFeeds(Rule $rule, RuleFeedsModel $feeds): void
    {
        $this->editor->change($rule, RuleDefinitionModel::fromRule($rule), $feeds);
    }

    private static function assertChosenFeeds(Rule $rule, Feed ...$feeds): void
    {
        self::assertFalse($rule->isForAllFeeds());
        self::assertSame(
            array_map(static fn (Feed $feed): int => $feed->requireId(), array_values($feeds)),
            array_map(
                static fn (Subscription $subscription): int => $subscription->getFeed()->requireId(),
                $rule->getSubscriptions(),
            ),
        );
    }

    private static function assertBackfillStartsOver(Rule $rule): void
    {
        self::assertTrue($rule->isBackfilling());
        self::assertSame(0, $rule->getMatchedUpToEntryId());
        self::assertTrue($rule->hasOpenBackfillCeiling());
    }

    private function addOnAllFeeds(RuleConditionKind $kind, string $text): Rule
    {
        return $this->editor->add($this->user, self::toMute($kind, $text), $this->onAllFeeds());
    }

    private static function toMute(RuleConditionKind $kind, string $text): RuleDefinitionModel
    {
        return new RuleDefinitionModel(new RuleConditionModel($kind, $text), RuleAction::Mute);
    }

    private static function toLabel(Label $label, string $text): RuleDefinitionModel
    {
        return new RuleDefinitionModel(
            new RuleConditionModel(RuleConditionKind::Words, $text),
            RuleAction::Label,
            $label->requireId(),
        );
    }

    private function onAllFeeds(): RuleFeedsModel
    {
        return new RuleFeedsModel(true, []);
    }

    private function only(Subscription ...$subscriptions): RuleFeedsModel
    {
        return new RuleFeedsModel(false, array_map(
            static fn (Subscription $subscription): int => $subscription->requireId(),
            array_values($subscriptions),
        ));
    }

    /** @return array{Entry, Entry} one post in the feed, then one in the other feed */
    private function persistMatchingPosts(): array
    {
        return [
            $this->persistEntry($this->feed, '(g+) here'),
            $this->persistEntry($this->otherFeed, '(g+) elsewhere'),
        ];
    }

    private function persistFinishedRuleOn(Feed $feed): Rule
    {
        return $this->finish($this->persistRestrictedRule($this->user, RuleConditionKind::Words, '(g+)', $feed));
    }

    private function persistFinishedRule(RuleConditionKind $kind, string $term): Rule
    {
        return $this->finish($this->persistRule($this->user, $kind, $term));
    }

    private function finish(Rule $rule): Rule
    {
        $rule->startBackfill();
        $rule->fixBackfillCeiling(1);
        $rule->advanceMatchedUpTo(1);
        $this->entityManager->flush();

        return $rule;
    }

    private function reload(Rule $rule): Rule
    {
        $this->entityManager->clear();
        $stored = $this->entityManager->find(Rule::class, $rule->requireId());
        self::assertInstanceOf(Rule::class, $stored);

        return $stored;
    }

    /** @return array<int, string> the muting rule by entry id; no key for a post that is not muted */
    private function findReasons(Entry ...$entries): array
    {
        $reasons = $this->mutedEntries->findReasonsForUser(
            $this->user->requireId(),
            array_map(static fn (Entry $entry): int => $entry->requireId(), array_values($entries)),
        );
        ksort($reasons);

        return array_map(static fn (RuleConditionModel $reason): string => $reason->term, $reasons);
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
}
