<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DiscussionVote;
use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\SocialLike;
use App\Entity\Subscription;
use App\Enum\EntryView;
use App\Repository\Exception\RecordNotFoundException;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The caller's entry list rows (entry, subscription, feed, folded state) for the list, search and id-hydration reads,
 * plus the per-entry subscription gate. Ingestion lookups and batch walks stay on EntryRepository.
 *
 * @extends ServiceEntityRepository<Entry>
 */
final class EntryListRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly EntryListRowHydrator $rowHydrator,
        private readonly SearchTermsPredicateBuilder $termsPredicateBuilder,
        private readonly EntryScopePredicates $scope,
        private readonly DuplicateCollapseDql $collapse,
        private readonly DateOrderedPage $dateOrderedPage,
        private readonly EntryProjection $projection,
        private readonly SubscriptionScopeRepository $subscriptionScopes,
        private readonly EntryDuplicateAttacher $duplicates,
    ) {
        parent::__construct($registry, Entry::class);
    }

    /**
     * Entries in the caller's feeds, keyset-paged on (sort instant, id) as EntryListSort defines it, with the
     * subscription's watermark folded into isHidden. `view` narrows the list.
     *
     * @return list<EntryListRow>
     */
    public function listForUser(EntryQuery $query): array
    {
        $listScope = $this->resolveListScope($query);
        if ($listScope === null) {
            return [];
        }
        $restrictToCandidates = $this->buildCandidateRestriction($query);
        if ($restrictToCandidates === null) {
            return [];
        }

        $ordering = $query->ordering();
        $applyScope = $listScope->buildFor($query);
        $collapseScope = $listScope->buildCollapseScope($query);

        $pageQuery = function () use (
            $query,
            $ordering,
            $restrictToCandidates,
            $applyScope,
            $collapseScope,
        ): QueryBuilder {
            $qb = $this->projection->orderedBy($this->projection->rowQueryBuilder($query->userId), $ordering)
                ->setMaxResults($query->limit);
            $restrictToCandidates($qb);
            $applyScope($qb, EntryAliases::primary());
            $this->collapse->apply($qb, $collapseScope, $query->userId);
            $this->projection->applyCursor($qb, $query->cursor, $ordering);

            return $qb;
        };
        $windowProbe = function () use ($query): QueryBuilder {
            $probe = $this->createQueryBuilder('e')->select('e.dates.effectiveDate AS effectiveDate');
            $probeOrdering = EntryListOrdering::byPublishedDate($query->order);
            $qb = $this->projection->orderedBy($probe, $probeOrdering);
            $this->projection->applyCursor($qb, $query->cursor, $probeOrdering);

            return $qb;
        };

        $rows = $this->dateOrderedPage->rows(
            $query,
            new DateOrderedQueries(
                $pageQuery,
                $windowProbe,
                $this->scopeProbe($query, $listScope),
            ),
        );
        $survivors = $this->rowHydrator->hydrateRows($rows);

        return $this->duplicates->attachDuplicates($survivors, $collapseScope, $query->userId);
    }

    /**
     * The liked and the labeled view page over the reader's like or label rows, never over every subscribed entry; null
     * when the view is known to hold none. Every other view lists without a candidate set.
     *
     * @return (\Closure(QueryBuilder): void)|null
     */
    private function buildCandidateRestriction(EntryQuery $query): ?\Closure
    {
        return match ($query->view) {
            EntryView::Liked => $this->buildLikedRestriction($query->userId),
            EntryView::Labeled => static function (QueryBuilder $qb): void {
                $qb->andWhere(EntryLabelDql::buildLabeledByReaderCondition(EntryAliases::primary()));
            },
            default => static function (): void {
            },
        };
    }

    /**
     * MySQL pages fastest over the liked ids fetched first. SQLite caps the variables a statement binds, which a list
     * of ids per like would pass, so there the likes stay in SQL. Null when MySQL found no like.
     *
     * @return (\Closure(QueryBuilder): void)|null
     */
    private function buildLikedRestriction(int $userId): ?\Closure
    {
        if (!DatabasePlatform::isMySql($this->getEntityManager()->getConnection())) {
            return static function (QueryBuilder $qb): void {
                $qb->andWhere(EntryLikeDql::buildLikedByReaderCondition(EntryAliases::primary()->entry));
                ThreadRootDql::restrict($qb, EntryAliases::primary());
            };
        }
        $likedEntryIds = $this->findLikedEntryIds($userId);
        if ($likedEntryIds === []) {
            return null;
        }

        return function (QueryBuilder $qb) use ($likedEntryIds): void {
            $this->scope->applyIds($qb, EntryAliases::primary(), $likedEntryIds);
        };
    }

    /**
     * What the mutes hide across all items (EntryQuery::requireMutedListing()), keyset-paged in the query's order
     * with no copy collapse: each muted copy is its own row.
     *
     * @return list<EntryListRow>
     */
    public function listMutedForUser(EntryQuery $query): array
    {
        $listScope = new EntryListScope($this->scope, null);
        $mutedQuery = $query->withMutedOnly();
        $ordering = $mutedQuery->ordering();
        $qb = $this->projection->orderedBy($this->projection->rowQueryBuilder($query->userId), $ordering)
            ->setMaxResults($query->limit);
        $listScope->buildFor($mutedQuery)($qb, EntryAliases::primary());
        $this->projection->applyCursor($qb, $query->cursor, $ordering);

        /** @var list<array<array-key, mixed>> $rows */
        $rows = $qb->getQuery()->getResult();

        return $this->rowHydrator->hydrateRows($rows);
    }

    /**
     * What the liked view lists, through the same scope and copy collapse so the badge matches the list. The poll asks
     * this every tick, so it starts from the reader's like rows, never from every subscribed entry.
     */
    public function countLikedForUser(int $userId): int
    {
        $restrictToLiked = $this->buildLikedRestriction($userId);
        if ($restrictToLiked === null) {
            return 0;
        }
        $applyScope = new EntryListScope($this->scope, null)->buildFor(new EntryQuery($userId, EntryView::Liked));
        $qb = $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->join(Subscription::class, 's', 'ON', 's.feed = e.feed AND s.user = :user');
        $restrictToLiked($qb);
        $applyScope($qb, EntryAliases::primary());
        $this->collapse->apply($qb, CollapseScope::fromScope($applyScope), $userId);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** @return list<int> the subscribed entries a local like, a network like or an up-vote of the reader reaches */
    private function findLikedEntryIds(int $userId): array
    {
        $likeRows = [
            $this->buildLikedEntryQuery(EntryState::class, 'liked.entry = e')
                ->andWhere(EntryLikeDql::buildLocalLikeCondition('liked')),
            $this->buildLikedEntryQuery(SocialLike::class, 'e.canonicalItem = liked.canonicalItem'),
            $this->buildLikedEntryQuery(DiscussionVote::class, 'e.canonicalItem = liked.canonicalItem')
                ->andWhere(EntryLikeDql::buildUpvoteCondition('liked')),
        ];
        $entryIds = array_merge(...array_map(
            fn (QueryBuilder $qb): array => $this->projection->scalarIds($qb->setParameter('user', $userId)),
            $likeRows,
        ));

        return array_values(array_unique($entryIds));
    }

    /** @param class-string $likeClass */
    private function buildLikedEntryQuery(string $likeClass, string $entryCondition): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('e.id')
            ->from($likeClass, 'liked')
            ->join(Entry::class, 'e', Join::ON, $entryCondition)
            ->join(Subscription::class, 's', Join::ON, 's.feed = e.feed AND s.user = :user')
            ->andWhere('liked.user = :user');
    }

    /**
     * @return \Closure(): QueryBuilder
     */
    private function scopeProbe(EntryQuery $query, EntryListScope $listScope): \Closure
    {
        return function () use ($query, $listScope): QueryBuilder {
            $qb = $this->createQueryBuilder('e')
                ->select('e.id')
                ->join(Subscription::class, 's', 'ON', 's.feed = e.feed AND s.user = :user')
                ->setParameter('user', $query->userId);
            $listScope->buildFor($query->inAllView())($qb, EntryAliases::primary());

            return $qb;
        };
    }

    /**
     * Entries whose title, summary or transcript holds every term, paged like the entry list. On MySQL the LIKEs use no
     * index: a rare term reads every subscribed entry, or every entry for a reader whose scope is walked in date order;
     * that cost is accepted and measured in #408. A big scope's walk lets a common term stop at the page. SQLite asks
     * its index.
     *
     * @return list<EntryListRow>
     */
    public function searchForUser(EntrySearchQuery $query): array
    {
        $applyScope = $this->buildSearchScope($query);
        $ordering = $query->ordering();
        $qb = $this->projection->orderedBy($this->projection->rowQueryBuilder($query->userId), $ordering)
            ->setMaxResults($query->limit);
        $applyScope($qb, EntryAliases::primary());
        $collapseScope = CollapseScope::fromScopes($applyScope, $this->buildSearchScope($query->withoutReadFilter()));
        $this->collapse->apply($qb, $collapseScope, $query->userId);
        $this->projection->applyCursor($qb, $query->cursor, $ordering);

        $rows = $this->dateOrderedPage->unwindowedRows($qb, $this->subscribedRootsProbe($query->userId));
        $survivors = $this->rowHydrator->hydrateRows($rows);

        return $this->duplicates->attachDuplicates($survivors, $collapseScope, $query->userId);
    }

    /**
     * Every root in the reader's feeds, those left out of All items too: what the plain search plan reads.
     *
     * @return \Closure(): QueryBuilder
     */
    private function subscribedRootsProbe(int $userId): \Closure
    {
        return function () use ($userId): QueryBuilder {
            $qb = $this->projection->subscribedEntriesQueryBuilder($userId)->select('e.id');
            ThreadRootDql::restrict($qb, EntryAliases::primary());

            return $qb;
        };
    }

    /**
     * @return \Closure(QueryBuilder, EntryAliases): void
     */
    private function buildSearchScope(EntrySearchQuery $query): \Closure
    {
        return function (QueryBuilder $qb, EntryAliases $aliases) use ($query): void {
            $this->scope->applySearch($qb, $aliases, $query);
        };
    }

    /**
     * The unread entries, no newer than $until, that a search-scoped mark-read flips. It uses the search's own term
     * predicate and hides what the search hides, so it marks exactly what the search lists.
     *
     * @return list<int>
     */
    public function unreadMatchingEntryIdsForUser(EntrySearchQuery $query, \DateTimeImmutable $until): array
    {
        // No id repeats. On MySQL DISTINCT only buys a temporary table; on SQLite it steers to a plan ~25 % faster.
        return $this->projection->scalarIds(
            $this->unreadMatchQueryBuilder($query)
                ->select('e.id')
                ->distinct(!DatabasePlatform::isMySql($this->getEntityManager()->getConnection()))
                ->andWhere('e.dates.effectiveDate <= :until')
                ->setParameter('until', $until),
        );
    }

    /**
     * The unread entries of a list, no newer than $until. Copies are not folded: marking only the shown one read would
     * bring its unread twin at the same address into the list.
     *
     * @return list<int>
     */
    public function findUnreadIdsUpTo(EntryQuery $query, \DateTimeImmutable $until): array
    {
        $listScope = $this->resolveListScope($query);
        $restrictToCandidates = $this->buildCandidateRestriction($query);
        if ($listScope === null || $restrictToCandidates === null) {
            return [];
        }
        $qb = $this->projection->unreadEntriesQueryBuilder($query->userId)
            ->select('e.id')
            ->andWhere('e.dates.effectiveDate <= :until')
            ->setParameter('until', $until);
        $restrictToCandidates($qb);
        $listScope->buildFor($query)($qb, EntryAliases::primary());

        return $this->projection->scalarIds($qb);
    }

    /**
     * The given ids as list rows, ordered like the entry list and never in the order asked for. The subscription
     * join is the access gate: an id from a feed the caller does not follow is dropped, even when a search index
     * returned it.
     *
     * @param list<int> $entryIds
     *
     * @return list<EntryListRow>
     */
    public function rowsByIdsForUser(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $applyScope = function (QueryBuilder $qb, EntryAliases $aliases) use ($entryIds): void {
            $this->scope->applyIds($qb, $aliases, $entryIds);
            $this->scope->applyNotMuted($qb, $aliases);
        };
        $rowQuery = $this->projection->newestFirst($this->projection->rowQueryBuilder($userId));
        $applyScope($rowQuery, EntryAliases::primary());
        $collapseScope = CollapseScope::fromScope($applyScope);
        $this->collapse->apply($rowQuery, $collapseScope, $userId);

        /** @var list<array<array-key, mixed>> $rows */
        $rows = $rowQuery->getQuery()->getResult();

        return $this->duplicates->attachDuplicates($this->rowHydrator->hydrateRows($rows), $collapseScope, $userId);
    }

    /**
     * The given ids as list rows, muted ones included and none collapsed, for a caller whose ids are settled: the rows
     * a page already shows, the muted page among them, or a story's picked articles. The subscription join stays the
     * access gate.
     *
     * @param list<int> $entryIds
     *
     * @return list<EntryListRow>
     */
    public function findCompletionRowsForUser(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $rowQuery = $this->projection->newestFirst($this->projection->rowQueryBuilder($userId));
        $this->scope->applyIds($rowQuery, EntryAliases::primary(), $entryIds);

        /** @var list<array<array-key, mixed>> $rows */
        $rows = $rowQuery->getQuery()->getResult();

        return $this->rowHydrator->hydrateRows($rows);
    }

    /**
     * One entry as a list row (entry + subscription + folded state) — the same
     * IDOR gate as the list. Lets a deep link open an entry the current list
     * page does not contain.
     */
    public function getRowForUser(int $userId, int $entryId): EntryListRow
    {
        /** @var array<array-key, mixed>|null $row */
        $row = $this->projection->rowQueryBuilder($userId)
            ->andWhere('e.id = :id')
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->setParameter('id', $entryId)
            ->getQuery()
            ->getOneOrNullResult();

        if ($row === null) {
            throw new RecordNotFoundException('No such entry.');
        }

        return $this->rowHydrator->hydrate($row);
    }

    /** The entry only if the caller subscribes to its feed — the IDOR gate for per-entry state writes. */
    public function getOneSubscribedForUser(int $userId, int $entryId): Entry
    {
        /** @var Entry|null $entry */
        $entry = $this->createQueryBuilder('e')
            ->join(Subscription::class, 's', 'ON', 's.feed = e.feed AND s.user = :user')
            ->andWhere('e.id = :id')
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->setParameter('id', $entryId)
            ->setParameter('user', $userId)
            ->getQuery()
            ->getOneOrNullResult();

        return $entry ?? throw new RecordNotFoundException('No such entry.');
    }

    /** The user's newest root entry carrying this URL hash across their subscriptions; the higher id breaks a tie. */
    public function findNewestSubscribedIdByUrlHash(int $userId, string $urlHash): ?int
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('e')
            ->select('e.id')
            ->join(Subscription::class, 's', 'ON', 's.feed = e.feed AND s.user = :user')
            ->andWhere('e.location.urlHash = :urlHash')
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->orderBy('e.dates.effectiveDate', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults(1)
            ->setParameter('urlHash', $urlHash)
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleColumnResult();

        return $ids === [] ? null : (int) $ids[0];
    }

    /**
     * The list's scope, or null when its feed group holds none of the caller's subscriptions. The group becomes a
     * constant id list so MySQL drives the page from `subscription`; the tag predicate forces a walk of every entry
     * (#1735).
     */
    private function resolveListScope(EntryQuery $query): ?EntryListScope
    {
        if ($query->feedGroup === null) {
            return new EntryListScope($this->scope, null);
        }
        $groupSubscriptionIds = $this->subscriptionScopes->idsForUserInFeedGroup($query->userId, $query->feedGroup);

        return $groupSubscriptionIds === [] ? null : new EntryListScope($this->scope, $groupSubscriptionIds);
    }

    private function unreadMatchQueryBuilder(EntrySearchQuery $query): QueryBuilder
    {
        $qb = $this->projection->unreadEntriesQueryBuilder($query->userId);
        $qb->andWhere($this->termsPredicateBuilder->build($qb, $query->terms, 'term'));
        ThreadRootDql::restrict($qb, EntryAliases::primary());
        $this->scope->applyNotMuted($qb, EntryAliases::primary());

        return $qb;
    }
}
