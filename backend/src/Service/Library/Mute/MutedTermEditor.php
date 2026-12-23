<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermLimitReachedException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTakenException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use App\Service\Library\Mute\Exception\MutedTermUnknownFeedException;
use App\Service\Library\Mute\Factory\MutedTermFactory;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\Model\MutedTermFeedsModel;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MutedTermEditor
{
    public const int TERMS_PER_USER = 100;

    private const int REMATCH_CHUNK_SIZE = 500;

    public function __construct(
        private MutedTermRepository $mutedTerms,
        private MutedEntryRepository $mutedEntries,
        private MutedTermCandidateRepository $candidates,
        private SubscriptionRepository $subscriptions,
        private MutedTermFactory $termFactory,
        private MutedEntryMatcher $matcher,
        private MutedTermLock $termLock,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws MutedTermLimitReachedException
     * @throws InvalidMutedTermException
     * @throws MutedTermNotAHandleException
     * @throws MutedTermTakenException
     * @throws MutedTermTooVagueException
     * @throws MutedTermUnknownFeedException
     */
    public function add(User $user, MutedTermDefinitionModel $definition, MutedTermFeedsModel $feeds): MutedTerm
    {
        $userId = $user->requireId();
        if ($this->mutedTerms->countForUser($userId) >= self::TERMS_PER_USER) {
            throw new MutedTermLimitReachedException(
                sprintf('A user mutes at most %d terms.', self::TERMS_PER_USER),
            );
        }
        $term = $this->termFactory->create($user, $definition);
        if ($this->mutedTerms->existsForUser($userId, $term->getKind(), $term->getNormalizedTerm())) {
            throw new MutedTermTakenException('This term is muted already.');
        }
        self::applyFeeds($term, $feeds, $this->requireSubscriptions($userId, $feeds));
        $this->entityManager->persist($term);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw new MutedTermTakenException('This term is muted already.', previous: $exception);
        }
        $this->startBackfill($term);

        return $term;
    }

    /** @throws MutedTermUnknownFeedException */
    public function changeFeeds(MutedTerm $term, MutedTermFeedsModel $feeds): void
    {
        $userId = $term->getUser()->requireId();
        $subscriptions = $this->requireSubscriptions($userId, $feeds);
        $broughtBackIds = $this->termLock->runChange(
            $term->requireId(),
            fn (): array => $this->changeLockedTerm($term, $feeds, $subscriptions),
        );
        $this->matchAgain($userId, $broughtBackIds);
    }

    /** For a feed the app swaps by itself: every term that chose $previous chooses $replacement as well. */
    public function replaceSubscription(Subscription $previous, Subscription $replacement): void
    {
        foreach ($this->mutedTerms->findAllForSubscription($previous) as $term) {
            $chosenIds = [...self::collectChosenIds($term), $replacement->requireId()];
            $this->changeFeeds($term, new MutedTermFeedsModel(false, array_values(array_unique($chosenIds))));
        }
    }

    /** Its rows go with it; the entries they held are matched again against the user's other terms. */
    public function remove(MutedTerm $term): void
    {
        $entryIds = $this->mutedEntries->findEntryIdsForTerm($term->requireId());
        $userId = $term->getUser()->requireId();
        $this->entityManager->remove($term);
        $this->entityManager->flush();
        $this->matchAgain($userId, $entryIds);
    }

    /**
     * The refresh reads the mark and the feeds that a slice or another request stored since the term was loaded.
     *
     * @param list<Subscription> $subscriptions
     *
     * @return list<int> the entries it brought back
     */
    private function changeLockedTerm(MutedTerm $term, MutedTermFeedsModel $feeds, array $subscriptions): array
    {
        $this->entityManager->refresh($term);
        $hasAddedFeed = self::hasAddedFeed($term, $feeds);
        if (!$hasAddedFeed && !self::hasDroppedFeed($term, $feeds)) {
            return [];
        }
        $broughtBackIds = $this->entityManager->wrapInTransaction(
            fn (): array => $this->storeFeeds($term, $feeds, $subscriptions),
        );
        if ($hasAddedFeed) {
            $this->startBackfill($term);
        }

        return $broughtBackIds;
    }

    /**
     * @param list<Subscription> $subscriptions
     *
     * @return list<int> the entries it brought back
     */
    private function storeFeeds(MutedTerm $term, MutedTermFeedsModel $feeds, array $subscriptions): array
    {
        self::applyFeeds($term, $feeds, $subscriptions);
        $this->entityManager->flush();

        return $feeds->allFeeds ? [] : $this->mutedEntries->deleteForTermOutsideFeeds(
            $term->requireId(),
            self::collectFeedIds($subscriptions),
        );
    }

    /**
     * The ceiling is read once the term and its feeds are committed: read before, an entry flushed in between would
     * escape both its arrival match and the backfill.
     */
    private function startBackfill(MutedTerm $term): void
    {
        $term->startBackfillUpTo($this->candidates->findNewestEntryId());
        $this->entityManager->flush();
    }

    /** @param list<int> $entryIds entries that lost the term that muted them */
    private function matchAgain(int $userId, array $entryIds): void
    {
        $terms = $this->mutedTerms->findModelsForUsers([$userId]);
        if ([] === $terms) {
            return;
        }
        foreach (array_chunk($entryIds, self::REMATCH_CHUNK_SIZE) as $chunk) {
            $this->matcher->matchTerms($terms, $this->candidates->findMatchableEntries($chunk));
        }
    }

    /**
     * @return list<Subscription> none for a term on all feeds
     *
     * @throws MutedTermUnknownFeedException
     */
    private function requireSubscriptions(int $userId, MutedTermFeedsModel $feeds): array
    {
        $subscriptions = $this->subscriptions->findAllByIdsForUser($userId, $feeds->subscriptionIds);
        if (\count($subscriptions) !== \count($feeds->subscriptionIds)) {
            throw new MutedTermUnknownFeedException('subscriptionIds must all be your feeds, without duplicates.');
        }

        return $subscriptions;
    }

    /** @param list<Subscription> $subscriptions */
    private static function applyFeeds(MutedTerm $term, MutedTermFeedsModel $feeds, array $subscriptions): void
    {
        if ($feeds->allFeeds) {
            $term->applyToAllFeeds();

            return;
        }
        $term->restrictToSubscriptions($subscriptions);
    }

    private static function hasAddedFeed(MutedTerm $term, MutedTermFeedsModel $feeds): bool
    {
        return !$term->isForAllFeeds()
            && ($feeds->allFeeds || [] !== array_diff($feeds->subscriptionIds, self::collectChosenIds($term)));
    }

    private static function hasDroppedFeed(MutedTerm $term, MutedTermFeedsModel $feeds): bool
    {
        return !$feeds->allFeeds
            && ($term->isForAllFeeds() || [] !== array_diff(self::collectChosenIds($term), $feeds->subscriptionIds));
    }

    /** @return list<int> */
    private static function collectChosenIds(MutedTerm $term): array
    {
        return array_map(
            static fn (Subscription $subscription): int => $subscription->requireId(),
            $term->getSubscriptions(),
        );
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
