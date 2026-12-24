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
        if ($this->rules->existsForUser($userId, $definition, $rule->getNormalizedTerm())) {
            throw new RuleTakenException(self::TAKEN);
        }
        self::applyFeeds($rule, $feeds, $this->requireSubscriptions($userId, $feeds));
        $rule->startBackfillUpTo($this->candidates->findNewestEntryId());
        $this->entityManager->persist($rule);
        $this->flushUnlessTaken();
        $this->startBackfill($rule);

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
        $this->changeUnderLock($rule, fn (Rule $stored): array =>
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

    /** What the rule did is undone, and the entries that brings back are matched again against the user's other rules. */
    public function remove(Rule $rule): void
    {
        $userId = $rule->getUser()->requireId();
        $ruleId = $rule->requireId();
        $broughtBackIds = $this->ruleLock->runChange($ruleId, function () use ($ruleId): array {
            $stored = $this->rules->findStored($ruleId);

            return null === $stored ? [] : $this->removeLocked($stored);
        });
        $this->matchAgain($userId, $broughtBackIds);
    }

    /** Matches nothing again: a label taken back could only pass to another rule that sets it, and those go too. */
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
                $this->removeLocked($stored);
            }
        });
    }

    private function changeFeeds(Rule $rule, RuleFeedsModel $feeds): void
    {
        $subscriptions = $this->requireSubscriptions($rule->getUser()->requireId(), $feeds);
        $this->changeUnderLock(
            $rule,
            fn (Rule $stored): array => $this->changeLockedFeeds($stored, $feeds, $subscriptions),
        );
    }

    /**
     * The change gets the rule as it is stored by then: a slice or another request may have written to it.
     *
     * @param \Closure(Rule): list<int> $change returns the entries it brought back
     */
    private function changeUnderLock(Rule $rule, \Closure $change): void
    {
        $userId = $rule->getUser()->requireId();
        $ruleId = $rule->requireId();
        $broughtBackIds = $this->ruleLock->runChange(
            $ruleId,
            fn (): array => $change($this->rules->requireOneForUser($userId, $ruleId)),
        );
        $this->matchAgain($userId, $broughtBackIds);
    }

    /** @return list<int> the entries it brought back */
    private function removeLocked(Rule $rule): array
    {
        return $this->entityManager->wrapInTransaction(fn (): array => $this->withdrawAndDelete($rule));
    }

    /** @return list<int> the entries it brought back */
    private function withdrawAndDelete(Rule $rule): array
    {
        $this->lockRow($rule);
        $broughtBackIds = $this->actions->withdraw($rule, []);
        $this->entityManager->remove($rule);

        return $broughtBackIds;
    }

    /**
     * Comes before any write to what the rule did: storing an arriving post's result locks the row too, and the other
     * order would deadlock.
     */
    private function lockRow(Rule $rule): void
    {
        $this->entityManager->lock($rule, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * @param list<Subscription> $subscriptions
     *
     * @return list<int> the entries it brought back
     */
    private function redefineLocked(
        Rule $rule,
        RuleDefinitionModel $definition,
        RuleFeedsModel $feeds,
        array $subscriptions,
    ): array {
        $user = $rule->getUser();
        $draft = $this->ruleFactory->create($user, $definition);
        $normalizedTerm = $draft->getNormalizedTerm();
        if ($this->rules->existsForUser($user->requireId(), $definition, $normalizedTerm, $rule->requireId())) {
            throw new RuleTakenException(self::TAKEN);
        }
        $broughtBackIds = $this->entityManager->wrapInTransaction(
            fn (): array => $this->storeDefinition($rule, $draft, $feeds, $subscriptions),
        );
        $this->startBackfill($rule);

        return $broughtBackIds;
    }

    /**
     * @param list<Subscription> $subscriptions
     *
     * @return list<int> the entries it brought back
     */
    private function storeDefinition(Rule $rule, Rule $draft, RuleFeedsModel $feeds, array $subscriptions): array
    {
        $this->lockRow($rule);
        $broughtBackIds = $this->actions->withdraw($rule, []);
        $rule->redefine($draft);
        self::applyFeeds($rule, $feeds, $subscriptions);
        $rule->startBackfillUpTo($this->candidates->findNewestEntryId());
        $this->flushUnlessTaken();

        return $broughtBackIds;
    }

    /**
     * @param list<Subscription> $subscriptions
     *
     * @return list<int> the entries it brought back
     */
    private function changeLockedFeeds(Rule $rule, RuleFeedsModel $feeds, array $subscriptions): array
    {
        $hasAddedFeed = self::hasAddedFeed($rule, $feeds);
        if (!$hasAddedFeed && !self::hasDroppedFeed($rule, $feeds)) {
            return [];
        }
        $broughtBackIds = $this->entityManager->wrapInTransaction(
            fn (): array => $this->storeFeeds($rule, $feeds, $subscriptions),
        );
        if ($hasAddedFeed) {
            $this->startBackfill($rule);
        }

        return $broughtBackIds;
    }

    /**
     * @param list<Subscription> $subscriptions
     *
     * @return list<int> the entries it brought back
     */
    private function storeFeeds(Rule $rule, RuleFeedsModel $feeds, array $subscriptions): array
    {
        $this->lockRow($rule);
        if (self::hasAddedFeed($rule, $feeds)) {
            $rule->startBackfillUpTo($this->candidates->findNewestEntryId());
        }
        self::applyFeeds($rule, $feeds, $subscriptions);
        $this->entityManager->flush();

        return $feeds->allFeeds ? [] : $this->actions->withdraw($rule, self::collectFeedIds($subscriptions));
    }

    private function flushUnlessTaken(): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw new RuleTakenException(self::TAKEN, previous: $exception);
        }
    }

    /**
     * The ceiling is read once the rule and its feeds are committed: read before, an entry flushed in between would
     * escape both its arrival match and the backfill. The write itself starts it too, in case the request breaks off
     * before this.
     */
    private function startBackfill(Rule $rule): void
    {
        $rule->startBackfillUpTo($this->candidates->findNewestEntryId());
        $this->entityManager->flush();
    }

    /** @param list<int> $entryIds entries a rule's result was taken from */
    private function matchAgain(int $userId, array $entryIds): void
    {
        if ([] === $entryIds) {
            return;
        }
        $rules = $this->rules->findModelsForUsers([$userId]);
        if ([] === $rules) {
            return;
        }
        foreach (array_chunk($entryIds, self::REMATCH_CHUNK_SIZE) as $chunk) {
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
