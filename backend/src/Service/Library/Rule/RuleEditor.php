<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleLimitReachedException;
use App\Service\Library\Rule\Exception\RuleNotAHandleException;
use App\Service\Library\Rule\Exception\RuleTakenException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Exception\RuleUnknownFeedException;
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
     */
    public function add(User $user, RuleDefinitionModel $definition, RuleFeedsModel $feeds): Rule
    {
        $userId = $user->requireId();
        if ($this->rules->countForUser($userId) >= self::RULES_PER_USER) {
            throw new RuleLimitReachedException(
                sprintf('A user mutes at most %d terms.', self::RULES_PER_USER),
            );
        }
        $rule = $this->ruleFactory->create($user, $definition);
        if ($this->rules->existsForUser($userId, $definition, $rule->getNormalizedTerm())) {
            throw new RuleTakenException('This term is muted already.');
        }
        self::applyFeeds($rule, $feeds, $this->requireSubscriptions($userId, $feeds));
        $this->entityManager->persist($rule);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw new RuleTakenException('This term is muted already.', previous: $exception);
        }
        $this->startBackfill($rule);

        return $rule;
    }

    /** @throws RuleUnknownFeedException */
    public function changeFeeds(Rule $rule, RuleFeedsModel $feeds): void
    {
        $userId = $rule->getUser()->requireId();
        $subscriptions = $this->requireSubscriptions($userId, $feeds);
        $broughtBackIds = $this->ruleLock->runChange(
            $rule->requireId(),
            fn (): array => $this->changeLockedRule($rule, $feeds, $subscriptions),
        );
        $this->matchAgain($userId, $broughtBackIds);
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
        $broughtBackIds = $this->ruleLock->runChange(
            $rule->requireId(),
            fn (): array => $this->entityManager->wrapInTransaction(fn (): array => $this->withdrawAndDelete($rule)),
        );
        $this->matchAgain($userId, $broughtBackIds);
    }

    /**
     * Locks the rule first: storing an arriving post's result locks it too, and the other order would deadlock.
     *
     * @return list<int> the entries it brought back
     */
    private function withdrawAndDelete(Rule $rule): array
    {
        $this->entityManager->lock($rule, LockMode::PESSIMISTIC_WRITE);
        $broughtBackIds = $this->actions->withdraw($rule, []);
        $this->entityManager->remove($rule);

        return $broughtBackIds;
    }

    /**
     * The refresh reads the mark and the feeds that a slice or another request stored since the rule was loaded.
     *
     * @param list<Subscription> $subscriptions
     *
     * @return list<int> the entries it brought back
     */
    private function changeLockedRule(Rule $rule, RuleFeedsModel $feeds, array $subscriptions): array
    {
        $this->entityManager->refresh($rule);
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
        self::applyFeeds($rule, $feeds, $subscriptions);
        $this->entityManager->flush();

        return $feeds->allFeeds ? [] : $this->actions->withdraw($rule, self::collectFeedIds($subscriptions));
    }

    /**
     * The ceiling is read once the rule and its feeds are committed: read before, an entry flushed in between would
     * escape both its arrival match and the backfill.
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
