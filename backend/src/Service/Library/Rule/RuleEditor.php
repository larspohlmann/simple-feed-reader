<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\Exception\RecordNotFoundException;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleLimitReachedException;
use App\Service\Library\Rule\Exception\RuleNotAHandleException;
use App\Service\Library\Rule\Exception\RuleTakenException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Exception\RuleUnknownFeedException;
use App\Service\Library\Rule\Exception\RuleUnknownLabelException;
use App\Service\Library\Rule\Factory\RuleFactory;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleFeedsModel;
use App\Service\Library\Rule\Model\WithdrawnResultsModel;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class RuleEditor
{
    public const int RULES_PER_USER = 100;

    private const int REMATCH_CHUNK_SIZE = 500;

    private const string TAKEN = 'This rule exists already.';

    public function __construct(
        private RuleRepository $rules,
        private RuleCandidateRepository $candidates,
        private SubscriptionRepository $subscriptions,
        private RuleFactory $ruleFactory,
        private RuleMatcher $matcher,
        private RuleActions $actions,
        private RuleLock $ruleLock,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws RuleLimitReachedException
     * @throws InvalidRuleException
     * @throws RuleNotAHandleException
     * @throws RuleTakenException
     * @throws RuleTooVagueException
     * @throws RuleUnknownFeedException
     * @throws RuleUnknownLabelException
     */
    public function add(User $user, RuleDefinitionModel $definition, RuleFeedsModel $feeds): Rule
    {
        $userId = $user->requireId();
        if ($this->rules->countForUser($userId) >= self::RULES_PER_USER) {
            throw new RuleLimitReachedException(
                sprintf('A user has at most %d rules.', self::RULES_PER_USER),
            );
        }
        $rule = $this->ruleFactory->create($user, $definition);
        if ($this->rules->existsLike($rule)) {
            throw new RuleTakenException(self::TAKEN);
        }
        self::applyFeeds($rule, $feeds, $this->requireSubscriptions($userId, $feeds));
        $rule->startBackfill();
        $this->entityManager->persist($rule);
        $this->flushUnlessTaken();

        return $rule;
    }

    /**
     * A new definition undoes what the rule did and matches from the start; new feeds alone keep the results in the
     * feeds that stay.
     *
     * @throws InvalidRuleException
     * @throws RecordNotFoundException when the rule is gone by now
     * @throws RuleNotAHandleException
     * @throws RuleTakenException
     * @throws RuleTooVagueException
     * @throws RuleUnknownFeedException
     * @throws RuleUnknownLabelException
     */
    public function change(Rule $rule, RuleDefinitionModel $definition, RuleFeedsModel $feeds): void
    {
        $subscriptions = $this->requireSubscriptions($rule->getUser()->requireId(), $feeds);
        $this->changeUnderLock($rule, fn (Rule $stored): ?WithdrawnResultsModel =>
            RuleDefinitionModel::fromRule($stored)->isSameAs($definition)
                ? $this->changeLockedFeeds($stored, $feeds, $subscriptions)
                : $this->redefineLocked($stored, $definition, $feeds, $subscriptions));
    }

    /** For a feed the app swaps by itself: every rule that chose $previous chooses $replacement as well. */
    public function replaceSubscription(Subscription $previous, Subscription $replacement): void
    {
        foreach ($this->rules->findAllForSubscription($previous) as $rule) {
            $chosenIds = [...$rule->getSubscriptionIds(), $replacement->requireId()];
            $this->changeFeeds($rule, new RuleFeedsModel(false, array_values(array_unique($chosenIds))));
        }
    }

    /** What the rule did is undone; a post it unmutes is matched against the other mutes. */
    public function remove(Rule $rule): void
    {
        $this->removeUnderLock($rule, $this->withdrawAll(...));
    }

    /** As remove(), but a label only this rule set stays, as the reader's own. */
    public function removeKeepingLabels(Rule $rule): void
    {
        $this->removeUnderLock($rule, $this->actions->release(...));
    }

    public function removeAllForLabel(Label $label): void
    {
        $labelId = $label->requireId();
        foreach ($this->rules->findForUser($label->getUser()->requireId()) as $rule) {
            if ($rule->getLabel()?->requireId() === $labelId) {
                $this->removeIfSetting($labelId, $rule->requireId());
            }
        }
    }

    private function removeIfSetting(int $labelId, int $ruleId): void
    {
        $this->ruleLock->runChange($ruleId, function () use ($labelId, $ruleId): void {
            $stored = $this->rules->findStored($ruleId);
            if (null !== $stored && $stored->getLabel()?->requireId() === $labelId) {
                $this->removeLocked($stored, $this->withdrawAll(...));
            }
        });
    }

    private function changeFeeds(Rule $rule, RuleFeedsModel $feeds): void
    {
        $subscriptions = $this->requireSubscriptions($rule->getUser()->requireId(), $feeds);
        $this->changeUnderLock(
            $rule,
            fn (Rule $stored): ?WithdrawnResultsModel => $this->changeLockedFeeds($stored, $feeds, $subscriptions),
        );
    }

    /**
     * The change gets the rule as it is stored by then: a slice or another request may have written to it.
     *
     * @param \Closure(Rule): ?WithdrawnResultsModel $change
     */
    private function changeUnderLock(Rule $rule, \Closure $change): void
    {
        $userId = $rule->getUser()->requireId();
        $ruleId = $rule->requireId();
        $withdrawn = $this->ruleLock->runChange(
            $ruleId,
            fn (): ?WithdrawnResultsModel => $change(
                $this->rules->findStored($ruleId) ?? throw new RecordNotFoundException('No such rule.'),
            ),
        );
        $this->matchAgain($userId, $withdrawn);
    }

    /** @param \Closure(Rule): WithdrawnResultsModel $giveUp */
    private function removeUnderLock(Rule $rule, \Closure $giveUp): void
    {
        $userId = $rule->getUser()->requireId();
        $ruleId = $rule->requireId();
        $withdrawn = $this->ruleLock->runChange($ruleId, function () use ($ruleId, $giveUp): ?WithdrawnResultsModel {
            $stored = $this->rules->findStored($ruleId);

            return null === $stored ? null : $this->removeLocked($stored, $giveUp);
        });
        $this->matchAgain($userId, $withdrawn);
    }

    /** @param \Closure(Rule): WithdrawnResultsModel $giveUp */
    private function removeLocked(Rule $rule, \Closure $giveUp): WithdrawnResultsModel
    {
        return $this->entityManager->wrapInTransaction(function () use ($rule, $giveUp): WithdrawnResultsModel {
            $this->lockRow($rule);
            $withdrawn = $giveUp($rule);
            $this->entityManager->remove($rule);

            return $withdrawn;
        });
    }

    private function withdrawAll(Rule $rule): WithdrawnResultsModel
    {
        return $this->actions->withdraw($rule, []);
    }

    /**
     * Comes before any write to what the rule did: storing an arriving post's result locks the row too, and the other
     * order would deadlock.
     */
    private function lockRow(Rule $rule): void
    {
        $this->entityManager->lock($rule, LockMode::PESSIMISTIC_WRITE);
    }

    /** @param list<Subscription> $subscriptions */
    private function redefineLocked(
        Rule $rule,
        RuleDefinitionModel $definition,
        RuleFeedsModel $feeds,
        array $subscriptions,
    ): WithdrawnResultsModel {
        $draft = $this->ruleFactory->create($rule->getUser(), $definition);
        if ($this->rules->existsLike($draft, $rule->requireId())) {
            throw new RuleTakenException(self::TAKEN);
        }

        return $this->entityManager->wrapInTransaction(
            fn (): WithdrawnResultsModel => $this->storeDefinition($rule, $draft, $feeds, $subscriptions),
        );
    }

    /** @param list<Subscription> $subscriptions */
    private function storeDefinition(
        Rule $rule,
        Rule $draft,
        RuleFeedsModel $feeds,
        array $subscriptions,
    ): WithdrawnResultsModel {
        $this->lockRow($rule);
        $withdrawn = $this->withdrawAll($rule);
        $rule->redefine($draft);
        self::applyFeeds($rule, $feeds, $subscriptions);
        $rule->startBackfill();
        $this->flushUnlessTaken();

        return $withdrawn;
    }

    /** @param list<Subscription> $subscriptions */
    private function changeLockedFeeds(
        Rule $rule,
        RuleFeedsModel $feeds,
        array $subscriptions,
    ): ?WithdrawnResultsModel {
        if (!self::hasAddedFeed($rule, $feeds) && !self::hasDroppedFeed($rule, $feeds)) {
            return null;
        }

        return $this->entityManager->wrapInTransaction(
            fn (): ?WithdrawnResultsModel => $this->storeFeeds($rule, $feeds, $subscriptions),
        );
    }

    /** @param list<Subscription> $subscriptions */
    private function storeFeeds(Rule $rule, RuleFeedsModel $feeds, array $subscriptions): ?WithdrawnResultsModel
    {
        $this->lockRow($rule);
        if (self::hasAddedFeed($rule, $feeds)) {
            $rule->startBackfill();
        }
        self::applyFeeds($rule, $feeds, $subscriptions);
        $this->entityManager->flush();

        return $feeds->allFeeds ? null : $this->actions->withdraw($rule, self::collectFeedIds($subscriptions));
    }

    private function flushUnlessTaken(): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw new RuleTakenException(self::TAKEN, previous: $exception);
        }
    }

    private function matchAgain(int $userId, ?WithdrawnResultsModel $withdrawn): void
    {
        if (null === $withdrawn || [] === $withdrawn->entryIds) {
            return;
        }
        $rules = array_values(array_filter(
            $this->rules->findModelsForUsers([$userId]),
            $withdrawn->allowsTakeoverBy(...),
        ));
        if ([] === $rules) {
            return;
        }
        foreach (array_chunk($withdrawn->entryIds, self::REMATCH_CHUNK_SIZE) as $chunk) {
            $this->matcher->matchRules($rules, $this->candidates->findMatchableEntries($chunk));
        }
    }

    /**
     * @return list<Subscription> none for a rule on all feeds
     *
     * @throws RuleUnknownFeedException
     */
    private function requireSubscriptions(int $userId, RuleFeedsModel $feeds): array
    {
        $subscriptions = $this->subscriptions->findAllByIdsForUser($userId, $feeds->subscriptionIds);
        if (\count($subscriptions) !== \count($feeds->subscriptionIds)) {
            throw new RuleUnknownFeedException('subscriptionIds must all be your feeds, without duplicates.');
        }

        return $subscriptions;
    }

    /** @param list<Subscription> $subscriptions */
    private static function applyFeeds(Rule $rule, RuleFeedsModel $feeds, array $subscriptions): void
    {
        if ($feeds->allFeeds) {
            $rule->applyToAllFeeds();

            return;
        }
        $rule->restrictToSubscriptions($subscriptions);
    }

    private static function hasAddedFeed(Rule $rule, RuleFeedsModel $feeds): bool
    {
        return !$rule->isForAllFeeds()
            && ($feeds->allFeeds || [] !== array_diff($feeds->subscriptionIds, $rule->getSubscriptionIds()));
    }

    private static function hasDroppedFeed(Rule $rule, RuleFeedsModel $feeds): bool
    {
        return !$feeds->allFeeds
            && ($rule->isForAllFeeds() || [] !== array_diff($rule->getSubscriptionIds(), $feeds->subscriptionIds));
    }

    /**
     * @param list<Subscription> $subscriptions
     *
     * @return list<int>
     */
    private static function collectFeedIds(array $subscriptions): array
    {
        return array_map(
            static fn (Subscription $subscription): int => $subscription->getFeed()->requireId(),
            $subscriptions,
        );
    }
}
