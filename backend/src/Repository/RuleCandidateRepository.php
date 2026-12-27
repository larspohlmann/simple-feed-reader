<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\EntryPlanHint;
use App\Doctrine\EntryPlanHintWalker;
use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Enum\RuleConditionKind;
use App\Enum\SocialNetwork;
use App\Service\Library\Rule\Model\MatchableEntryModel;
use App\Service\Library\Rule\Model\RuleSliceModel;
use App\Service\Library\Search\Support\LikePattern;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final readonly class RuleCandidateRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** 0 while no entry exists. */
    public function findNewestEntryId(): int
    {
        return (int) $this->entityManager->createQuery(sprintf('SELECT MAX(entry.id) FROM %s entry', Entry::class))
            ->getSingleScalarResult();
    }

    /** The id of the span-th entry above the given one, of whatever feed; null when fewer exist. */
    public function findSpanEndEntryId(int $afterEntryId, int $span): ?int
    {
        $query = $this->entityManager->createQuery(
            sprintf('SELECT e.id AS id FROM %s e WHERE e.id > :after ORDER BY e.id', Entry::class),
        )
            ->setParameter('after', $afterEntryId)
            ->setFirstResult($span - 1)
            ->setMaxResults(1);
        EntryPlanHintWalker::apply($query, EntryPlanHint::IdWalk);
        /** @var list<array{id: int|string}> $rows */
        $rows = $query->getScalarResult();

        return isset($rows[0]) ? (int) $rows[0]['id'] : null;
    }

    /**
     * The entries, of whatever feed, with an id up to the position and up to the ceiling.
     *
     * @return array{passed: int, total: int}
     */
    public function countEntriesPassed(int $positionEntryId, int $ceilingEntryId): array
    {
        // `+ 0` keeps SQLite off the rowid range, which reads every wide row; it ignores the hint below.
        $query = $this->entityManager->createQuery(sprintf(
            'SELECT COUNT(e.id) AS total, SUM(CASE WHEN e.id <= :position THEN 1 ELSE 0 END) AS passed'
            . ' FROM %s e WHERE e.id + 0 <= :ceiling',
            Entry::class,
        ))
            ->setParameter('position', $positionEntryId)
            ->setParameter('ceiling', $ceilingEntryId);
        EntryPlanHintWalker::apply($query, EntryPlanHint::FeedRootWalk);
        /** @var array{total: int|string, passed: int|string|null} $row */
        $row = $query->getSingleResult(AbstractQuery::HYDRATE_SCALAR);

        return ['passed' => (int) $row['passed'], 'total' => (int) $row['total']];
    }

    /**
     * The feed's entries after the given id, lowest id first: a keyset walk over the feed's own entries.
     *
     * @return list<MatchableEntryModel>
     */
    public function findFeedEntriesAfter(int $feedId, int $afterEntryId, int $limit): array
    {
        return $this->readMatchable(
            $this->buildMatchableQuery()
                ->where('entry.feed = :feed')
                ->andWhere('entry.id > :after')
                ->orderBy('entry.id')
                ->setMaxResults($limit)
                ->setParameter('feed', $feedId)
                ->setParameter('after', $afterEntryId),
        );
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<MatchableEntryModel>
     */
    public function findMatchableEntries(array $entryIds): array
    {
        if ([] === $entryIds) {
            return [];
        }

        return $this->readMatchable(
            $this->buildMatchableQuery()->where('entry.id IN (:entryIds)')->setParameter('entryIds', $entryIds),
        );
    }

    /**
     * @param list<int> $feedIds
     *
     * @return array<int, list<int>> keyed by feed id: the ids of its subscribers who have at least one rule
     */
    public function findSubscriberIdsWithRulesByFeedIds(array $feedIds): array
    {
        if ([] === $feedIds) {
            return [];
        }

        /** @var list<array{feedId: int|string, userId: int|string}> $rows */
        $rows = $this->entityManager->createQuery(sprintf(
            'SELECT IDENTITY(subscription.feed) AS feedId, IDENTITY(subscription.user) AS userId FROM %s subscription'
            . ' WHERE subscription.feed IN (:feedIds)'
            . ' AND EXISTS (SELECT 1 FROM %s rule WHERE rule.user = subscription.user)',
            Subscription::class,
            Rule::class,
        ))
            ->setParameter('feedIds', $feedIds)
            ->getScalarResult();

        $subscriberIds = [];
        foreach ($rows as $row) {
            $subscriberIds[(int) $row['feedId']][] = (int) $row['userId'];
        }

        return $subscriberIds;
    }

    /**
     * The entries of the user's subscribed feeds with an id in the slice, lowest id first, narrowed by the rule's
     * prefilter, which only drops entries that cannot match; the matcher decides the rest.
     *
     * @return list<MatchableEntryModel>
     */
    public function findCandidates(RuleSliceModel $slice, int $limit): array
    {
        if ([] === $slice->feedIds) {
            return [];
        }
        $queryBuilder = $this->buildMatchableQuery()
            ->where('entry.id > :after')
            ->andWhere('entry.id <= :upTo')
            ->andWhere(sprintf(
                'EXISTS (SELECT 1 FROM %s subscription'
                . ' WHERE subscription.feed = entry.feed AND subscription.user = :user)',
                Subscription::class,
            ))
            ->orderBy('entry.id')
            ->setMaxResults($limit)
            ->setParameter('after', $slice->afterEntryId)
            ->setParameter('upTo', $slice->upToEntryId)
            ->setParameter('user', $slice->userId);
        if (null !== $slice->feedIds) {
            $queryBuilder->andWhere('entry.feed IN (:feedIds)')->setParameter('feedIds', $slice->feedIds);
        }
        $this->applyTermPrefilter($queryBuilder, $slice);

        return $this->readMatchable($queryBuilder);
    }

    private function buildMatchableQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(
                'entry.id AS entryId',
                'feed.id AS feedId',
                'entry.headline.title AS title',
                'entry.text.summary AS summary',
                'feed.network AS network',
                'entry.author.profileUrl AS authorUrl',
            )
            ->from(Entry::class, 'entry')
            ->join('entry.feed', 'feed');
    }

    /** @return list<MatchableEntryModel> */
    private function readMatchable(QueryBuilder $queryBuilder): array
    {
        /**
         * @var list<array{
         *     entryId: int|string, feedId: int|string, title: string, summary: ?string,
         *     network: ?SocialNetwork, authorUrl: ?string,
         * }> $rows
         */
        $rows = $queryBuilder->getQuery()->getArrayResult();

        return array_map(
            static fn (array $row): MatchableEntryModel => new MatchableEntryModel(
                (int) $row['entryId'],
                (int) $row['feedId'],
                $row['title'],
                $row['summary'],
                $row['network'],
                $row['authorUrl'],
            ),
            $rows,
        );
    }

    private function applyTermPrefilter(QueryBuilder $queryBuilder, RuleSliceModel $slice): void
    {
        if (RuleConditionKind::Account === $slice->kind) {
            $queryBuilder->andWhere('feed.network IS NOT NULL');
        }
        $fragment = $slice->prefilterFragment;
        if (null === $fragment) {
            return;
        }
        $queryBuilder->setParameter('fragment', LikePattern::containing($fragment));
        $queryBuilder->andWhere(match ($slice->kind) {
            RuleConditionKind::Words => self::likeAny('entry.headline.title', 'entry.text.summary'),
            RuleConditionKind::Title => self::likeAny('entry.headline.title'),
            RuleConditionKind::Account => self::likeAny('entry.author.profileUrl'),
            RuleConditionKind::Category => sprintf(
                "EXISTS (SELECT 1 FROM %s entryCategory WHERE entryCategory.entry = entry"
                . " AND entryCategory.label LIKE :fragment ESCAPE '%s')",
                EntryCategory::class,
                LikePattern::ESCAPE_CHARACTER,
            ),
        });
    }

    private static function likeAny(string ...$columns): string
    {
        return '(' . implode(' OR ', array_map(
            static fn (string $column): string => sprintf(
                "%s LIKE :fragment ESCAPE '%s'",
                $column,
                LikePattern::ESCAPE_CHARACTER,
            ),
            $columns,
        )) . ')';
    }
}
