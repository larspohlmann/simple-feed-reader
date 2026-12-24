<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;

/**
 * Hides every copy of an article or an item but the lowest-id one in scope, as a plain WHERE so a page still holds
 * `limit` rows. A cross-post group keeps only its earliest-published member, judged in scope without the read filter.
 * The article fold hides a post only under an in-scope outlet entry, never under another post.
 * The semi-join takes the outer query's own scope callback: a survivor picked outside the scope leaves a hole.
 * One semi-join per key: on MySQL an `OR` of the keys loses the indexes and walks every subscribed entry.
 */
final readonly class DuplicateCollapseDql
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function apply(QueryBuilder $qb, CollapseScope $scope, int $userId): void
    {
        foreach ($this->buildConditions($qb, $scope, '') as $condition) {
            $qb->andWhere($condition);
        }
        $qb->setParameter('user', $userId);
    }

    /**
     * apply() as one condition, for a second collapse in one query; $aliasPrefix keeps the two apart. The caller binds
     * :user.
     */
    public function buildCondition(QueryBuilder $qb, CollapseScope $scope, string $aliasPrefix): string
    {
        return '(' . implode(') AND (', $this->buildConditions($qb, $scope, $aliasPrefix)) . ')';
    }

    /** @return list<string> */
    private function buildConditions(QueryBuilder $qb, CollapseScope $scope, string $aliasPrefix): array
    {
        $item = self::resolveJoinAlias($qb, 'e.canonicalItem', 'collapseItem');
        $conditions = [
            self::hideWhenEarlierExists('e.location.urlHash', $this->buildEarlierCopyDql(
                'location.urlHash',
                EntryAliases::collapse()->withPrefix($aliasPrefix),
                $scope->copies,
            )),
            self::hideWhenEarlierExists('e.canonicalItem', $this->buildEarlierCopyDql(
                'canonicalItem',
                EntryAliases::itemCollapse()->withPrefix($aliasPrefix),
                $scope->copies,
            )),
            self::hideWhenEarlierExists(
                $item . '.crossPostHash',
                $this->buildEarlierCrossPostDql(
                    $item,
                    EntryAliases::crossPostCollapse()->withPrefix($aliasPrefix),
                    $scope->crossPosts,
                ),
            ),
        ];
        if ($scope->foldsArticles) {
            $feed = self::resolveJoinAlias($qb, 'e.feed', 'collapseFeed');
            $conditions[] = self::hideWhenEarlierExists(
                'e.location.articleHash',
                $this->buildOutletArticleDql(
                    $feed,
                    EntryAliases::articleCollapse()->withPrefix($aliasPrefix),
                    $scope->copies,
                ),
            );
        }

        return $conditions;
    }

    private static function hideWhenEarlierExists(string $key, string $earlierDql): string
    {
        return \sprintf('%s IS NULL OR NOT EXISTS (%s)', $key, $earlierDql);
    }

    private static function resolveJoinAlias(QueryBuilder $qb, string $association, string $fallbackAlias): string
    {
        /** @var array<string, list<Join>> $joins */
        $joins = $qb->getDQLPart('join');
        foreach ($joins['e'] ?? [] as $join) {
            if ($join->getJoin() === $association && $join->getAlias() !== null) {
                return $join->getAlias();
            }
        }
        $qb->leftJoin($association, $fallbackAlias);

        return $fallbackAlias;
    }

    /**
     * @param \Closure(QueryBuilder, EntryAliases): void $applyScope
     */
    private function buildEarlierCopyDql(string $sharedField, EntryAliases $aliases, \Closure $applyScope): string
    {
        $earlier = $aliases->entry;
        $inner = $this->buildSubscribedEntryQuery($aliases)
            ->andWhere(\sprintf('%1$s.%2$s = e.%2$s', $earlier, $sharedField))
            ->andWhere(\sprintf('%s.id < e.id', $earlier));
        $applyScope($inner, $aliases);

        return $inner->getDQL();
    }

    /**
     * @param \Closure(QueryBuilder, EntryAliases): void $applyScope
     */
    private function buildEarlierCrossPostDql(string $item, EntryAliases $aliases, \Closure $applyScope): string
    {
        $earlier = $aliases->entry;
        $crossPostItem = 'crossPostItem' . ucfirst($earlier);
        $inner = $this->buildSubscribedEntryQuery($aliases)
            ->join(\sprintf('%s.canonicalItem', $earlier), $crossPostItem)
            ->andWhere(\sprintf('%s.crossPostHash = %s.crossPostHash', $crossPostItem, $item))
            ->andWhere(\sprintf('%s <> %s', $crossPostItem, $item))
            // Hole-free only while every copy of an item shares publishedAt; a kind whose copies diverge loses groups.
            ->andWhere(\sprintf(
                '%1$s.dates.publishedAt < e.dates.publishedAt'
                . ' OR (%1$s.dates.publishedAt = e.dates.publishedAt AND %1$s.id < e.id)',
                $earlier,
            ));
        $applyScope($inner, $aliases);

        return $inner->getDQL();
    }

    /**
     * @param \Closure(QueryBuilder, EntryAliases): void $applyScope
     */
    private function buildOutletArticleDql(string $outerFeed, EntryAliases $aliases, \Closure $applyScope): string
    {
        $outlet = $aliases->entry;
        $articleFeed = 'articleFeed' . ucfirst($outlet);
        $inner = $this->buildSubscribedEntryQuery($aliases)
            ->join(\sprintf('%s.feed', $outlet), $articleFeed)
            ->andWhere(\sprintf('%s.location.articleHash = e.location.articleHash', $outlet))
            ->andWhere(\sprintf('%s.network IS NULL AND %s.network IS NOT NULL', $articleFeed, $outerFeed));
        $applyScope($inner, $aliases);

        return $inner->getDQL();
    }

    private function buildSubscribedEntryQuery(EntryAliases $aliases): QueryBuilder
    {
        $entry = $aliases->entry;

        return $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(Entry::class, $entry)
            ->join(Subscription::class, $aliases->subscription, 'ON', \sprintf(
                '%1$s.feed = %2$s.feed AND %1$s.user = :user',
                $aliases->subscription,
                $entry,
            ))
            ->leftJoin(EntryState::class, $aliases->state, 'ON', \sprintf(
                '%1$s.entry = %2$s AND %1$s.user = :user',
                $aliases->state,
                $entry,
            ))
            ->leftJoin(EntryShare::class, $aliases->share, 'ON', \sprintf(
                '%1$s.entry = %2$s AND %1$s.user = :user',
                $aliases->share,
                $entry,
            ))
            ->andWhere(ThreadRootDql::buildRootOnly($entry));
    }
}
