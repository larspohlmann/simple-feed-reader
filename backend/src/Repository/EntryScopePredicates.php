<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Feed;
use App\Enum\EntryView;
use App\Enum\InclusionSurface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;

/**
 * The entry-list scope filters, applied to a given EntryAliases set so the
 * list, its duplicate-collapse semi-join and the unread counts share one definition.
 * Holds no query state; the caller passes the aliases and the query.
 */
final readonly class EntryScopePredicates
{
    public function __construct(private SearchTermsPredicateBuilder $terms)
    {
    }

    /** Leaves out the feed group: the list resolves it to subscription ids first, see inSubscriptions(). */
    public function applyList(QueryBuilder $qb, EntryAliases $aliases, EntryQuery $query): void
    {
        ThreadRootDql::restrict($qb, $aliases);
        if ($query->subscriptionId !== null) {
            $qb->andWhere($aliases->subscriptionKey() . ' = :sid')->setParameter('sid', $query->subscriptionId);
        }
        if ($query->tagId !== null) {
            TagScopeDql::restrict($qb, $aliases->subscription, $query->tagId);
        }
        if ($query->networkScope !== null) {
            $this->joinNetworkFeeds($qb, $aliases);
            NetworkScopeDql::restrict($qb, $aliases->networkFeed, $query->networkScope);
        }
        if ($query->labelScope !== null || $query->view === EntryView::Labeled) {
            $this->inLabels($qb, $aliases, $query->labelScope);
        }
        if ($query->unreadOnly) {
            $this->unread($qb, $aliases);
        }
        // The muted list holds all that rules hide, as Settings counts it, not only what All items would show.
        if ($query->hidesExcludedFeeds() && !$query->mutedOnly) {
            InclusionScopeDql::restrict($qb, $aliases->subscription, InclusionSurface::AllItems);
        }
        $this->applyView($qb, $aliases, $query->view);
        $this->applyMuting($qb, $aliases, $query);
    }

    private function applyMuting(QueryBuilder $qb, EntryAliases $aliases, EntryQuery $query): void
    {
        if ($query->mutedOnly) {
            $qb->andWhere(MutedEntryDql::buildMutedOnly($aliases->entry));
            if ($query->mutedRuleId !== null) {
                $qb->andWhere(MutedEntryDql::buildMutedByRule($aliases->entry))
                    ->setParameter('mutedRuleId', $query->mutedRuleId);
            }

            return;
        }
        if ($query->view->hidesMutedEntries()) {
            $this->applyNotMuted($qb, $aliases);
        }
    }

    /** Through the `:user` the caller binds, as every list-row and collapse query does. */
    public function applyNotMuted(QueryBuilder $qb, EntryAliases $aliases): void
    {
        MutedEntryDql::restrict($qb, $aliases);
    }

    private function joinNetworkFeeds(QueryBuilder $qb, EntryAliases $aliases): void
    {
        $qb->innerJoin(\sprintf('%s.feed', $aliases->entry), $aliases->networkFeed)
            ->andWhere($aliases->networkKey() . ' IS NOT NULL');
    }

    /**
     * @param non-empty-list<int> $subscriptionIds
     */
    public function inSubscriptions(QueryBuilder $qb, EntryAliases $aliases, array $subscriptionIds): void
    {
        $qb->andWhere($aliases->subscriptionKey() . ' IN (:subscriptionIds)')
            ->setParameter('subscriptionIds', $subscriptionIds);
    }

    public function inSavedSearches(QueryBuilder $qb, EntryAliases $aliases): void
    {
        $feed = 'searchFeed' . ucfirst($aliases->entry);

        ThreadRootDql::restrict($qb, $aliases);
        InclusionScopeDql::restrict($qb, $aliases->subscription, InclusionSurface::SavedSearches);
        $qb->andWhere(\sprintf(
            'EXISTS (SELECT 1 FROM %1$s %2$s WHERE %2$s = %3$s.feed AND %4$s)',
            Feed::class,
            $feed,
            $aliases->entry,
            SavedSearchNetworkDql::buildIncluded($feed),
        ));
        $this->applyNotMuted($qb, $aliases);
    }

    /** Only the caller's labels count, through the `:user` every list-row query binds; no scope takes any of them. */
    private function inLabels(QueryBuilder $qb, EntryAliases $aliases, ?LabelScope $scope): void
    {
        if ($scope !== null && $scope->labelId === null) {
            $qb->andWhere(EntryLabelDql::buildUnlabeledCondition($aliases));

            return;
        }
        $qb->andWhere(EntryLabelDql::buildLabeledCondition($aliases, $scope));
        if ($scope !== null) {
            $qb->setParameter('labelScopeId', $scope->labelId);
        }
    }

    public function applySearch(QueryBuilder $qb, EntryAliases $aliases, EntrySearchQuery $query): void
    {
        $qb->andWhere($this->terms->build($qb, $query->terms, 'term', $aliases->entry));
        ThreadRootDql::restrict($qb, $aliases);
        $this->applyNotMuted($qb, $aliases);
        if ($query->feedIds !== null) {
            $qb->andWhere($aliases->entry . '.feed IN (:searchFeedIds)')
                ->setParameter('searchFeedIds', $query->feedIds);
        }
        if ($query->unread) {
            $this->unread($qb, $aliases);
        }
    }

    /**
     * @param list<int> $entryIds
     */
    public function applyIds(QueryBuilder $qb, EntryAliases $aliases, array $entryIds): void
    {
        $qb->andWhere(\sprintf('%s.id IN (:ids)', $aliases->entry))->setParameter('ids', $entryIds);
        ThreadRootDql::restrict($qb, $aliases);
    }

    private function applyView(QueryBuilder $qb, EntryAliases $aliases, EntryView $view): void
    {
        switch ($view) {
            case EntryView::Unread:
                $this->unread($qb, $aliases);
                break;
            case EntryView::Favorites:
                $qb->andWhere($aliases->state . '.favoritedAt IS NOT NULL');
                break;
            case EntryView::Kept:
                $qb->andWhere($aliases->state . '.keptAt IS NOT NULL');
                break;
            case EntryView::Shared:
                $qb->andWhere($aliases->share . '.sharedAt IS NOT NULL');
                break;
            case EntryView::Liked:
                $qb->andWhere(EntryLikeDql::exists($aliases));
                break;
            case EntryView::Viewed:
                $qb->andWhere($aliases->state . '.isViewed = :flag')->setParameter('flag', true, Types::BOOLEAN);
                break;
            default:
                break;
        }
    }

    public function unread(QueryBuilder $qb, EntryAliases $aliases): void
    {
        $qb->andWhere(UnreadDql::predicate($aliases))->setParameter('notHidden', false, Types::BOOLEAN);
    }
}
