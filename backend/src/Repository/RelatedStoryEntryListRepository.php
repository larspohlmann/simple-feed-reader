<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CanonicalItem;
use App\Entity\Entry;
use App\Entity\Subscription;
use App\Entity\TrendingStoryEntry;
use App\Service\Curation\Trending\Model\RelatedStoryModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Entry>
 */
final class RelatedStoryEntryListRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly EntryListRowHydrator $rowHydrator,
        private readonly DuplicateCollapseDql $collapse,
        private readonly EntryProjection $projection,
    ) {
        parent::__construct($registry, Entry::class);
    }

    /** @return list<int> */
    public function findEntryStoryIds(int $userId, int $entryId): array
    {
        return $this->findStoryIds(
            'SELECT DISTINCT story.id FROM trending_story story'
            . ' JOIN trending_story_entry member ON member.story_id = story.id'
            . ' WHERE story.user_id = ? AND member.entry_id = ?',
            [$userId, $entryId],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
    }

    /**
     * One branch per way a member carries the link: an OR across both joins starts from no url_hash index.
     *
     * @return list<int>
     */
    public function findLinkStoryIds(int $userId, string $urlHash): array
    {
        return $this->findStoryIds(
            'SELECT story.id FROM shared_link link'
            . ' JOIN trending_story_entry member ON member.shared_link_id = link.id'
            . ' JOIN trending_story story ON story.id = member.story_id'
            . ' WHERE link.url_hash = ? AND story.user_id = ?'
            . ' UNION'
            . ' SELECT story.id FROM entry member_entry'
            . ' JOIN trending_story_entry member ON member.entry_id = member_entry.id'
            . ' JOIN trending_story story ON story.id = member.story_id'
            . ' WHERE member_entry.url_hash = ? AND story.user_id = ?',
            [$urlHash, $userId, $urlHash, $userId],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    /**
     * Hidden stories included; none while the reader has Trending switched off.
     *
     * @param list<int> $entryIds
     *
     * @return array<int, list<int>> the newest join first; an entry in no story has no key
     */
    public function findStoryIdsByEntry(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }
        /** @var list<array{entryId: int|string, storyId: int|string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT member.entry_id AS entryId, story.id AS storyId FROM trending_story_entry member'
            . ' JOIN trending_story story ON story.id = member.story_id'
            . ' LEFT JOIN user_reading_settings settings ON settings.user_id = story.user_id'
            . ' WHERE member.entry_id IN (:entryIds) AND story.user_id = :user'
            . ' AND COALESCE(settings.trending_enabled, 1) = 1'
            . ' ORDER BY story.last_joined_at DESC, story.id DESC',
            ['user' => $userId, 'entryIds' => $entryIds],
            ['user' => ParameterType::INTEGER, 'entryIds' => ArrayParameterType::INTEGER],
        );
        $storyIdsByEntry = [];
        foreach ($rows as $row) {
            $storyIdsByEntry[(int) $row['entryId']][] = (int) $row['storyId'];
        }

        return $storyIdsByEntry;
    }

    /** @param list<int> $storyIds */
    public function findLatestJoinedStory(int $userId, array $storyIds): ?RelatedStoryModel
    {
        if ($storyIds === []) {
            return null;
        }
        /** @var array{id: int|string, followId: int|string|null}|false $row */
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT story.id AS id, follow.story_id AS followId FROM trending_story story'
            . ' LEFT JOIN trending_story_follow follow ON follow.story_id = story.id AND follow.user_id = :user'
            . ' WHERE story.user_id = :user AND story.id IN (:storyIds)'
            . ' ORDER BY story.last_joined_at DESC, story.id DESC LIMIT 1',
            ['user' => $userId, 'storyIds' => $storyIds],
            ['user' => ParameterType::INTEGER, 'storyIds' => ArrayParameterType::INTEGER],
        );

        return $row === false ? null : new RelatedStoryModel((int) $row['id'], $row['followId'] !== null);
    }

    public function readEntryExclusion(int $entryId): RelatedStoryExclusion
    {
        /** @var array{id: int|string, urlHash: ?string, itemId: int|string|null, crossPostHash: ?string}|null $row */
        $row = CollapseKeyDql::project($this->createQueryBuilder('e'))
            ->andWhere('e.id = :entryId')
            ->setParameter('entryId', $entryId)
            ->getQuery()
            ->getOneOrNullResult();
        if ($row === null) {
            return RelatedStoryExclusion::forEntry($entryId, null, null, null);
        }

        return RelatedStoryExclusion::forEntry(
            $entryId,
            $row['urlHash'],
            $row['itemId'] === null ? null : (int) $row['itemId'],
            $row['crossPostHash'],
        );
    }

    public function readLinkExclusion(string $urlHash): RelatedStoryExclusion
    {
        /** @var int|string|false $sharedLinkId */
        $sharedLinkId = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM shared_link WHERE url_hash = ?',
            [$urlHash],
            [ParameterType::STRING],
        );

        return RelatedStoryExclusion::forLink($urlHash, $sharedLinkId === false ? null : (int) $sharedLinkId);
    }

    /** @return list<EntryListRow> */
    public function listMembers(RelatedStoryListQuery $query): array
    {
        $ordering = $query->page->ordering();
        $qb = $this->projection->orderedBy($this->projection->rowQueryBuilder($query->userId), $ordering)
            ->setMaxResults($query->page->limit);
        $this->restrictToRelated($qb, $query);
        $this->projection->applyCursor($qb, $query->page->cursor, $ordering);

        /** @var list<array<array-key, mixed>> $rows */
        $rows = $qb->getQuery()->getResult();

        return array_map(fn (array $row): EntryListRow => $this->rowHydrator->hydrate($row), $rows);
    }

    public function countMembers(RelatedStoryListQuery $query): int
    {
        $qb = $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->join(Subscription::class, 's', 'ON', 's.feed = e.feed AND s.user = :user');
        $this->restrictToRelated($qb, $query);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function restrictToRelated(QueryBuilder $qb, RelatedStoryListQuery $query): void
    {
        $this->applyRelated($qb, EntryAliases::primary(), $query);
        ThreadRootDql::restrict($qb, EntryAliases::primary());
        $this->collapse->apply(
            $qb,
            CollapseScope::fromScope(fn (QueryBuilder $scoped, EntryAliases $aliases) => $this->applyRelated(
                $scoped,
                $aliases,
                $query,
            )),
            $query->userId,
        );
    }

    /** On the primary alias and inside the collapse subquery alike, or a collapsed copy punches a hole in the page. */
    private function applyRelated(QueryBuilder $qb, EntryAliases $aliases, RelatedStoryListQuery $query): void
    {
        $exclusion = $query->exclusion;
        $entry = $aliases->entry;
        $member = 'relatedMember' . ucfirst($entry);
        $linkClause = $exclusion->sharedLinkId === null ? '' : \sprintf(
            ' AND (%1$s.link IS NULL OR %1$s.link <> :excludedLink)',
            $member,
        );
        // An IN, not a correlated EXISTS: SQLite then starts from the stories' members, not every subscribed entry.
        $qb->andWhere(\sprintf(
            '%3$s.id IN (SELECT IDENTITY(%2$s.entry) FROM %1$s %2$s WHERE %2$s.story IN (:relatedStories)%4$s)',
            TrendingStoryEntry::class,
            $member,
            $entry,
            $linkClause,
        ))->setParameter('relatedStories', $query->storyIds, ArrayParameterType::INTEGER);
        if ($exclusion->sharedLinkId !== null) {
            $qb->setParameter('excludedLink', $exclusion->sharedLinkId);
        }
        $this->excludeCopies($qb, $entry, $exclusion);
        MutedEntryDql::restrict($qb, $aliases);
    }

    private function excludeCopies(QueryBuilder $qb, string $entry, RelatedStoryExclusion $exclusion): void
    {
        if ($exclusion->entryId !== null) {
            $qb->andWhere($entry . '.id <> :excludedEntry')->setParameter('excludedEntry', $exclusion->entryId);
        }
        if ($exclusion->urlHash !== null) {
            $qb->andWhere(\sprintf('(%1$s.location.urlHash IS NULL OR %1$s.location.urlHash <> :excludedUrl)', $entry))
                ->setParameter('excludedUrl', $exclusion->urlHash);
        }
        if ($exclusion->itemId !== null) {
            $qb->andWhere(\sprintf(
                '(IDENTITY(%1$s.canonicalItem) IS NULL OR IDENTITY(%1$s.canonicalItem) <> :excludedItem)',
                $entry,
            ))->setParameter('excludedItem', $exclusion->itemId);
        }
        if ($exclusion->crossPostHash !== null) {
            $qb->andWhere(\sprintf(
                'NOT EXISTS (SELECT 1 FROM %1$s excludedItem%2$s WHERE excludedItem%2$s = %2$s.canonicalItem'
                . ' AND excludedItem%2$s.crossPostHash = :excludedCrossPost)',
                CanonicalItem::class,
                $entry,
            ))->setParameter('excludedCrossPost', $exclusion->crossPostHash);
        }
    }

    /**
     * @param list<mixed> $parameters
     * @param list<ParameterType> $types
     *
     * @return list<int>
     */
    private function findStoryIds(string $sql, array $parameters, array $types): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn($sql, $parameters, $types);

        return array_map(intval(...), $ids);
    }
}
