<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Exception\InvalidSelectionException;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermLimitReachedException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTakenException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use App\Service\Library\Mute\Factory\MutedTermFactory;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\Model\MutedTermFeedsModel;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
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
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws MutedTermLimitReachedException
     * @throws InvalidMutedTermException
     * @throws InvalidSelectionException
     * @throws MutedTermNotAHandleException
     * @throws MutedTermTakenException
     * @throws MutedTermTooVagueException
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

    /** @throws InvalidSelectionException */
    public function changeFeeds(MutedTerm $term, MutedTermFeedsModel $feeds): void
    {
        $userId = $term->getUser()->requireId();
        $subscriptions = $this->requireSubscriptions($userId, $feeds);
        [$broughtBackIds, $hasAddedFeed] = $this->entityManager->wrapInTransaction(
            fn (): array => $this->changeLockedTerm($term, $feeds, $subscriptions),
        );
        $this->matchAgain($userId, $broughtBackIds);
        if ($hasAddedFeed) {
            $this->startBackfill($term);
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
     * The refresh waits for a backfill slice that is matching the term, and reads what it left behind.
     *
     * @param list<Subscription> $subscriptions
     *
     * @return array{list<int>, bool} the entries it brought back, and whether the term gained a feed
     */
    private function changeLockedTerm(MutedTerm $term, MutedTermFeedsModel $feeds, array $subscriptions): array
    {
        $this->entityManager->refresh($term, LockMode::PESSIMISTIC_WRITE);
        $hasAddedFeed = self::hasAddedFeed($term, $feeds);
        if (!$hasAddedFeed && !self::hasDroppedFeed($term, $feeds)) {
            return [[], false];
        }
        self::applyFeeds($term, $feeds, $subscriptions);
        $this->entityManager->flush();
        $broughtBackIds = $feeds->allFeeds ? [] : $this->mutedEntries->deleteForTermOutsideFeeds(
            $term->requireId(),
            self::collectFeedIds($subscriptions),
        );

        return [$broughtBackIds, $hasAddedFeed];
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
     * @throws InvalidSelectionException
     */
    private function requireSubscriptions(int $userId, MutedTermFeedsModel $feeds): array
    {
        $subscriptions = $this->subscriptions->findAllByIdsForUser($userId, $feeds->subscriptionIds);
        if (\count($subscriptions) !== \count($feeds->subscriptionIds)) {
            throw new InvalidSelectionException('subscriptionIds must all be your feeds, without duplicates.');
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
