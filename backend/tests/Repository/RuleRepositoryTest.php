<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\Exception\RecordNotFoundException;
use App\Repository\RuleRepository;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\RecordsQueries;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class RuleRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use RecordsQueries;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('mute-owner@example.com', new \DateTimeImmutable('2026-11-29 10:00:00'));
        $this->other = new User('mute-other@example.com', new \DateTimeImmutable('2026-11-29 10:00:00'));
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->other);
        $this->entityManager->flush();
    }

    public function testFindForUserListsOnlyThatUsersRulesOldestFirst(): void
    {
        $first = $this->persistRule($this->user, RuleConditionKind::Words, 'Bayern');
        $this->persistRule($this->other, RuleConditionKind::Words, 'Hamburg');
        $second = $this->persistRule($this->user, RuleConditionKind::Account, '@alice');

        self::assertSame(
            [$first->requireId(), $second->requireId()],
            array_map(
                static fn (Rule $rule): int => $rule->requireId(),
                $this->rules()->findForUser($this->user->requireId()),
            ),
        );
    }

    public function testFindModelsForUsersSpansTheListedUsersAndCountForUserCountsOne(): void
    {
        $bayern = $this->persistRule($this->user, RuleConditionKind::Words, 'Bayern');
        $hamburg = $this->persistRule($this->other, RuleConditionKind::Account, '@Hamburg');
        [$userId, $otherId] = [$this->user->requireId(), $this->other->requireId()];

        self::assertEquals(
            [
                new RuleModel(
                    $bayern->requireId(),
                    $userId,
                    RuleAction::Mute,
                    RuleConditionKind::Words,
                    'bayern',
                    null,
                ),
                new RuleModel(
                    $hamburg->requireId(),
                    $otherId,
                    RuleAction::Mute,
                    RuleConditionKind::Account,
                    'hamburg',
                    null,
                ),
            ],
            $this->rules()->findModelsForUsers([$userId, $otherId]),
        );
        self::assertSame([], $this->rules()->findModelsForUsers([]));
        self::assertSame(1, $this->rules()->countForUser($this->user->requireId()));
    }

    public function testExistsForUserComparesTheNormalizedTermExactly(): void
    {
        $this->persistRule($this->user, RuleConditionKind::Words, 'Bayern');
        $userId = $this->user->requireId();
        $otherId = $this->other->requireId();
        $words = self::toMute(RuleConditionKind::Words);
        $account = self::toMute(RuleConditionKind::Account);

        self::assertTrue($this->rules()->existsForUser($userId, $words, 'bayern'));
        self::assertFalse($this->rules()->existsForUser($userId, $words, 'bayérn'));
        self::assertFalse($this->rules()->existsForUser($userId, $account, 'bayern'));
        self::assertFalse($this->rules()->existsForUser($otherId, $words, 'bayern'));
    }

    public function testExistsForUserTellsLabelsApartAndLeavesOutTheExcludedRule(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $other = $this->labelNamed($this->user, 'Other');
        $rule = $this->persistLabelingRule($label, 'bayern');
        $userId = $this->user->requireId();
        $condition = new RuleConditionModel(RuleConditionKind::Words, 'Bayern');
        $setsLabel = new RuleDefinitionModel($condition, RuleAction::Label, $label->requireId());
        $setsOther = new RuleDefinitionModel($condition, RuleAction::Label, $other->requireId());

        self::assertTrue($this->rules()->existsForUser($userId, $setsLabel, 'bayern'));
        self::assertFalse($this->rules()->existsForUser($userId, $setsOther, 'bayern'));
        self::assertFalse($this->rules()->existsForUser($userId, self::toMute($condition->kind), 'bayern'));
        self::assertFalse($this->rules()->existsForUser($userId, $setsLabel, 'bayern', $rule->requireId()));
        self::assertTrue($this->rules()->existsForUser($userId, $setsLabel, 'bayern', $rule->requireId() + 1));
    }

    public function testAModelNamesTheLabelItsRuleSets(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $this->persistLabelingRule($label);
        $this->persistRule($this->user, RuleConditionKind::Words, 'Bayern');

        self::assertSame([$label->requireId(), null], array_map(
            static fn (RuleModel $model): ?int => $model->labelId,
            $this->rules()->findModelsForUsers([$this->user->requireId()]),
        ));
    }

    public function testRequireOneForUserRefusesAnotherUsersRule(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'Bayern');

        self::assertSame(
            $rule->requireId(),
            $this->rules()->requireOneForUser($this->user->requireId(), $rule->requireId())->requireId(),
        );
        $this->expectException(RecordNotFoundException::class);

        $this->rules()->requireOneForUser($this->other->requireId(), $rule->requireId());
    }

    public function testRequireOneForUserRefusesARuleWithAnotherAction(): void
    {
        $userId = $this->user->requireId();
        $mute = $this->persistRule($this->user, RuleConditionKind::Words, 'election');
        $labelRule = $this->persistLabelingRule($this->labelNamed($this->user, 'Politics'));

        self::assertSame($mute, $this->rules()->requireOneForUser($userId, $mute->requireId(), RuleAction::Mute));
        self::assertSame($labelRule, $this->rules()->requireOneForUser($userId, $labelRule->requireId()));
        $this->expectException(RecordNotFoundException::class);

        $this->rules()->requireOneForUser($userId, $labelRule->requireId(), RuleAction::Mute);
    }

    public function testFindBackfillingRuleIdsListsOnlyRulesBelowTheirCeiling(): void
    {
        $caughtUp = $this->persistRule($this->user, RuleConditionKind::Words, 'done');
        $caughtUp->startBackfillUpTo(10);
        $caughtUp->advanceMatchedUpTo(10);
        $running = $this->persistRule($this->user, RuleConditionKind::Words, 'running');
        $running->startBackfillUpTo(10);
        $running->advanceMatchedUpTo(4);
        $this->persistRule($this->user, RuleConditionKind::Words, 'fresh');
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame([$running->requireId()], $this->rules()->findBackfillingRuleIds());
        self::assertTrue($this->rules()->hasBackfilling());
    }

    public function testHasBackfillingIsFalseOnceEveryRuleCaughtUp(): void
    {
        $caughtUp = $this->persistRule($this->user, RuleConditionKind::Words, 'done');
        $caughtUp->startBackfillUpTo(10);
        $caughtUp->advanceMatchedUpTo(10);
        $this->persistRule($this->user, RuleConditionKind::Words, 'fresh');
        $this->entityManager->flush();

        self::assertSame([], $this->rules()->findBackfillingRuleIds());
        self::assertFalse($this->rules()->hasBackfilling());
    }

    public function testHasRuleIgnoresWhetherTheBackfillIsDone(): void
    {
        self::assertFalse($this->rules()->hasRule());

        $caughtUp = $this->persistRule($this->user, RuleConditionKind::Words, 'done');
        $caughtUp->startBackfillUpTo(10);
        $caughtUp->advanceMatchedUpTo(10);
        $this->entityManager->flush();

        self::assertTrue($this->rules()->hasRule());
    }

    public function testTheSameNormalizedTermTwiceForOneUserAndKindIsRefusedByTheDatabase(): void
    {
        $this->persistRule($this->user, RuleConditionKind::Words, 'Bayern');
        $this->persistRule($this->other, RuleConditionKind::Words, 'Bayern');
        $this->persistRule($this->user, RuleConditionKind::Account, 'bayern');
        $this->expectException(UniqueConstraintViolationException::class);

        $this->persistRule($this->user, RuleConditionKind::Words, 'BAYERN');
    }

    public function testUnsubscribingTakesTheFeedOutOfTheRule(): void
    {
        $left = $this->persistSubscription('https://a.example.com/feed');
        $stays = $this->persistSubscription('https://b.example.com/feed');
        $this->persistRestrictedRule(
            $this->user,
            RuleConditionKind::Words,
            'Bayern',
            $left->getFeed(),
            $stays->getFeed(),
        );

        $this->deleteSubscription($left);

        [$rule] = $this->rules()->findForUser($this->user->requireId());
        self::assertSame([$stays->requireId()], $rule->getSubscriptionIds());
    }

    public function testUnsubscribingTheLastFeedLeavesTheRuleRestricted(): void
    {
        $only = $this->persistSubscription('https://a.example.com/feed');
        $this->persistRestrictedRule($this->user, RuleConditionKind::Words, 'Bayern', $only->getFeed());

        $this->deleteSubscription($only);

        [$rule] = $this->rules()->findForUser($this->user->requireId());
        self::assertFalse($rule->isForAllFeeds());
        self::assertSame([], $rule->getSubscriptions());
    }

    public function testFindForUserReadsTheChosenFeedsInOneQuery(): void
    {
        $first = $this->persistSubscription('https://a.example.com/feed');
        $second = $this->persistSubscription('https://b.example.com/feed');
        $this->persistRestrictedRule($this->user, RuleConditionKind::Words, 'Bayern', $first->getFeed());
        $this->persistRestrictedRule($this->user, RuleConditionKind::Words, 'Hamburg', $second->getFeed());
        $this->entityManager->clear();
        $this->startRecordingQueries();

        $chosen = array_map(
            static fn (Rule $rule): array => $rule->getSubscriptionIds(),
            $this->rules()->findForUser($this->user->requireId()),
        );

        self::assertSame([[$first->requireId()], [$second->requireId()]], $chosen);
        self::assertCount(1, $this->recordedQueriesMatching('#rule_subscription#'));
    }

    public function testFindChosenFeedIdsIsKeyedByRule(): void
    {
        $feedA = $this->persistSubscription('https://a.example.com/feed')->getFeed();
        $feedB = $this->persistSubscription('https://b.example.com/feed')->getFeed();
        $first = $this->persistRestrictedRule($this->user, RuleConditionKind::Words, 'Bayern', $feedA, $feedB);
        $second = $this->persistRestrictedRule($this->user, RuleConditionKind::Words, 'Hamburg', $feedB);
        $emptied = $this->persistRestrictedRule($this->user, RuleConditionKind::Words, 'Bremen');
        $this->persistRestrictedRule($this->user, RuleConditionKind::Words, 'unasked', $feedA);

        self::assertSame(
            [
                $first->requireId() => [$feedA->requireId(), $feedB->requireId()],
                $second->requireId() => [$feedB->requireId()],
                $emptied->requireId() => [],
            ],
            $this->rules()->findChosenFeedIds([$first->requireId(), $second->requireId(), $emptied->requireId()]),
        );
        self::assertSame([], $this->rules()->findChosenFeedIds([]));
    }

    private static function toMute(RuleConditionKind $kind): RuleDefinitionModel
    {
        return new RuleDefinitionModel(new RuleConditionModel($kind, 'Bayern'), RuleAction::Mute);
    }

    private function persistSubscription(string $url): Subscription
    {
        $createdAt = new \DateTimeImmutable('2026-11-29 11:00:00');
        $subscription = new Subscription($this->user, $this->persistFeed($url), $createdAt);
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    /** Raw SQL, so only the database's cascade can take the link with it. */
    private function deleteSubscription(Subscription $subscription): void
    {
        $this->entityManager->getConnection()->delete('subscription', ['id' => $subscription->requireId()]);
        $this->entityManager->clear();
    }

    private function rules(): RuleRepository
    {
        $repository = $this->entityManager->getRepository(Rule::class);
        self::assertInstanceOf(RuleRepository::class, $repository);

        return $repository;
    }
}
