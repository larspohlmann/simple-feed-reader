<?php

declare(strict_types=1);

namespace App\Service\Library\SavedPosts;

use App\Entity\EntryGuid;
use App\Entity\Subscription;
use App\Repository\EntryRepository;
use App\Repository\SavedPostRepository;
use App\Service\Library\SavedPosts\Model\SavedCopiesModel;
use App\Service\Library\SavedPosts\Model\SavedCopyModel;
use App\Service\Library\SavedPosts\Pass\SavedCopyPlan;
use App\Service\Library\SavedPosts\Support\SavedOrigin;
use App\Service\Library\Search\EntryIndexer;

/**
 * Runs before an unsubscribe (#1666): posts made favourite, kept, shared or labelled by hand move to a kept feed, else
 * a copy.
 */
final readonly class SavedPostRescue
{
    public function __construct(
        private SavedPostRepository $savedPosts,
        private SavedFeeds $savedFeeds,
        private SavedStateMover $stateMover,
        private EntryRepository $entries,
        private EntryIndexer $indexer,
    ) {
    }

    /**
     * @param list<Subscription> $leaving one unsubscribe call's subscriptions, none of them a saved feed
     *
     * @return list<int> the copies it created, to index once the caller's transaction committed
     */
    public function rescueFrom(array $leaving): array
    {
        $leavingFeedIds = array_map(
            static fn (Subscription $subscription): int => $subscription->getFeed()->requireId(),
            $leaving,
        );
        $copyIds = [];
        foreach ($leaving as $subscription) {
            array_push($copyIds, ...$this->rescue($subscription, $leavingFeedIds));
        }

        return $copyIds;
    }

    /** @param list<int> $copyIds */
    public function indexCopies(array $copyIds): void
    {
        $this->indexer->index($this->entries->findAllByIds($copyIds));
    }

    /**
     * @param list<int> $leavingFeedIds
     *
     * @return list<int> the copies created
     */
    private function rescue(Subscription $subscription, array $leavingFeedIds): array
    {
        $userId = $subscription->getUser()->requireId();
        $flagged = $this->savedPosts->findFlagged($userId, $subscription->getFeed()->requireId());
        if ([] === $flagged) {
            return [];
        }
        $twins = $this->savedPosts->findKeptTwins($userId, $flagged, $leavingFeedIds);
        $copies = $this->copied($subscription, array_keys(array_diff_key($flagged, $twins)));
        $this->stateMover->move($userId, $twins + $copies->held + $copies->created);

        return array_values($copies->created);
    }

    /** @param list<int> $entryIds */
    private function copied(Subscription $subscription, array $entryIds): SavedCopiesModel
    {
        if ([] === $entryIds) {
            return new SavedCopiesModel([], []);
        }
        $savedFeed = $this->savedFeeds->ensureSubscription(
            $subscription->getUser(),
            $subscription->getFeed()->getNetwork(),
        );
        $copy = new SavedCopyModel($savedFeed->getFeed()->requireId(), SavedOrigin::buildPoster($subscription));
        $origin = SavedOrigin::buildOrigin($subscription);
        $held = [];
        $created = [];
        while ([] !== $entryIds) {
            $plan = $this->loadPlan($copy->savedFeedId, $entryIds);
            $made = $this->copyEntries($copy, $plan);
            $this->savedPosts->copyCompanions($copy->savedFeedId, $made, $origin);
            $held += $plan->merged();
            $created += $made;
            $entryIds = $plan->deferred();
        }

        return new SavedCopiesModel($held, $created);
    }

    /** @param list<int> $entryIds */
    private function loadPlan(int $savedFeedId, array $entryIds): SavedCopyPlan
    {
        $originals = $this->savedPosts->findOriginals($entryIds);

        return new SavedCopyPlan(
            $originals,
            $this->savedPosts->findHeld($savedFeedId, SavedCopyPlan::heldHashesToAsk($originals)),
        );
    }

    /** @return array<int, int> */
    private function copyEntries(SavedCopyModel $copy, SavedCopyPlan $plan): array
    {
        return $this->savedPosts->copyInto($copy, $plan->plain()) + $this->renamedCopies($copy, $plan->renamed());
    }

    /**
     * @param array<int, EntryGuid> $guidsByEntryId
     *
     * @return array<int, int>
     */
    private function renamedCopies(SavedCopyModel $copy, array $guidsByEntryId): array
    {
        $created = [];
        foreach ($guidsByEntryId as $entryId => $guid) {
            $created[$entryId] = $this->savedPosts->copyRenamed($copy, $entryId, $guid);
        }

        return $created;
    }
}
