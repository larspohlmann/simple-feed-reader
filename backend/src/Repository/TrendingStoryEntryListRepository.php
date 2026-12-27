<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\Subscription;
use App\Entity\TrendingStoryEntry;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Exception\TrendingStoryNotFoundException;
use App\Service\Curation\Trending\Model\NewSourcesModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\StoryLifespanModel;
use App\Service\Curation\Trending\Model\StorySourcesModel;
use App\Service\Curation\Trending\Model\UnreadMemberModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Entry>
 */
final class TrendingStoryEntryListRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly EntryListRowHydrator $rowHydrator,
        private readonly DuplicateCollapseDql $collapse,
        private readonly EntryProjection $projection,
        private readonly EntryScopePredicates $scopes,
    ) {
        parent::__construct($registry, Entry::class);
    }

    /** @return StoryHeadingModel|null null for a story with no stored title and no member in a feed its reader subscribes to */
    public function findHeading(TrendingStoryListQuery $query): ?StoryHeadingModel
    {
        /** @var array{title: string|null, synopsis: string|null}|false $row */
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT ' . TrendingStoryTitleSql::title() . ' AS title, story.llm_synopsis AS synopsis'
            . ' FROM trending_story story WHERE story.id = ? AND story.user_id = ?',
            [$query->storyId, $query->userId],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );

        if ($row === false || $row['title'] === null) {
            return null;
        }

        return new StoryHeadingModel($row['title'], $row['synopsis']);
    }

    public function requireLifespan(TrendingStoryListQuery $query): StoryLifespanModel
    {
        /** @var array{first_joined_at: string, last_joined_at: string}|false $row */
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT story.first_joined_at, story.last_joined_at'
            . ' FROM trending_story story WHERE story.id = ? AND story.user_id = ?',
            [$query->storyId, $query->userId],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        if ($row === false) {
            throw new TrendingStoryNotFoundException(
                \sprintf('User %d has no Trending story with id %d.', $query->userId, $query->storyId),
            );
        }

        return new StoryLifespanModel(
            NaiveUtc::parse($row['first_joined_at']),
            NaiveUtc::parse($row['last_joined_at']),
        );
    }

    /** @return list<EntryListRow> */
    public function listMembers(TrendingStoryListQuery $query): array
    {
        $ordering = $query->page->ordering();
        $qb = $this->projection->orderedBy($this->projection->rowQueryBuilder($query->userId), $ordering)
            ->setMaxResults($query->page->limit)
            ->setParameter('story', $query->storyId);
        $this->restrictToRootMembers($qb);
        $this->collapse->apply($qb, CollapseScope::fromScope($this->applyMembership(...)), $query->userId);
        if ($query->page->onlyUnread) {
            $this->scopes->unread($qb, EntryAliases::primary());
        }
        $this->projection->applyCursor($qb, $query->page->cursor, $ordering);

        /** @var list<array<array-key, mixed>> $rows */
        $rows = $qb->getQuery()->getResult();

        return array_map(fn (array $row): EntryListRow => $this->rowHydrator->hydrate($row), $rows);
    }

    /**
     * @param list<int> $storyIds
     *
     * @return array<int, list<int>> entry ids by story id; a story without such a post has no key
     */
    public function findPostIdsWithoutArticleByStory(TrendingWindow $window, array $storyIds): array
    {
        if ($storyIds === []) {
            return [];
        }

        /** @var list<array{story_id: int|string, entry_id: int|string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT shown.story_id, shown.entry_id FROM trending_story_entry shown'
            . ' JOIN feed shown_feed ON shown_feed.id = shown.feed_id'
            . ' JOIN entry shown_entry ON shown_entry.id = shown.entry_id'
            . ' WHERE shown.story_id IN (:storyIds) AND ' . TrendingPlacementSql::buildPlacedCondition($window, 'shown')
            . ' AND shown_feed.network IS NOT NULL AND shown.article_site IS NULL'
            . ' AND ' . ThreadRootSql::buildRootOnly('shown_entry'),
            ['storyIds' => $storyIds],
            ['storyIds' => ArrayParameterType::INTEGER],
        );

        $postIds = [];
        foreach ($rows as $row) {
            $postIds[(int) $row['story_id']][] = (int) $row['entry_id'];
        }

        return $postIds;
    }

    /**
     * @param list<int> $storyIds
     *
     * @return array<int, int> by story id; a story with no visible member has no key
     */
    public function countMembersByStory(int $userId, array $storyIds): array
    {
        if ($storyIds === []) {
            return [];
        }

        $qb = $this->projection->subscribedEntriesQueryBuilder($userId)
            ->select('IDENTITY(followed.story) AS storyId', 'COUNT(e.id) AS memberCount')
            ->groupBy('followed.story');
        $this->restrictToMembersByStory($qb, $userId, $storyIds);

        /** @var list<array{storyId: int, memberCount: int}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return array_column($rows, 'memberCount', 'storyId');
    }

    /**
     * The unread ones among the members countMembersByStory() counts, for several stories at once.
     *
     * @param list<int> $storyIds
     *
     * @return array<int, list<UnreadMemberModel>> by ascending entry id by story; a story with none unread has no key
     */
    public function findUnreadMembersByStory(int $userId, array $storyIds): array
    {
        if ($storyIds === []) {
            return [];
        }

        $qb = $this->projection->unreadEntriesQueryBuilder($userId)
            ->select(
                'IDENTITY(followed.story) AS storyId',
                'e.id AS entryId',
                'followed.joinedAt AS joinedAt',
                'e.dates.effectiveDate AS effectiveDate',
            )
            ->orderBy('e.id');
        $this->restrictToMembersByStory($qb, $userId, $storyIds);

        /**
         * @var list<array{
         *     storyId: int|string, entryId: int|string,
         *     joinedAt: \DateTimeImmutable, effectiveDate: \DateTimeImmutable,
         * }> $rows
         */
        $rows = $qb->getQuery()->getArrayResult();
        $membersByStory = [];
        foreach ($rows as $row) {
            $membersByStory[(int) $row['storyId']][] = new UnreadMemberModel(
                (int) $row['entryId'],
                $row['joinedAt'],
                $row['effectiveDate'],
            );
        }

        return $membersByStory;
    }

    /**
     * The story's sources and shares over all its members, as its page lists them, counted as Trending counts a
     * window's; its new sources over the day window's placed members, as the Trending list counts them (#3306).
     */
    public function countSourcesAndShares(
        TrendingStoryListQuery $query,
        \DateTimeImmutable $risingSince,
    ): StorySourcesModel {
        /** @var array{outlet_count: int|string, share_count: int|string} $row */
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT ' . TrendingSourcesSql::sources() . ' AS outlet_count, '
            . TrendingSourcesSql::SHARES . ' AS share_count'
            . self::buildCountedMembers(TrendingSourcesSql::noEarlierCopies(null)),
            ['story' => $query->storyId],
            ['story' => ParameterType::INTEGER],
        );

        return new StorySourcesModel(
            (int) $row['outlet_count'],
            (int) $row['share_count'],
            new NewSourcesModel($this->countNewSources($query, $risingSince), $risingSince),
        );
    }

    private function countNewSources(TrendingStoryListQuery $query, \DateTimeImmutable $risingSince): int
    {
        /** @var int|string $newSourceCount */
        $newSourceCount = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT ' . TrendingSourcesSql::newSources() . self::buildCountedMembers([
                TrendingPlacementSql::buildPlacedCondition(TrendingWindow::Day, 'story_member'),
                ...TrendingSourcesSql::noEarlierCopies(TrendingWindow::Day),
            ]),
            ['story' => $query->storyId, 'risingSince' => $risingSince],
            ['story' => ParameterType::INTEGER, 'risingSince' => Types::DATETIME_IMMUTABLE],
        );

        return (int) $newSourceCount;
    }

    /** @param list<string> $conditions what a member must meet besides being an unmuted root of `:story` */
    private static function buildCountedMembers(array $conditions): string
    {
        return TrendingSourcesSql::MEMBERS . ' WHERE ' . implode(' AND ', [
            'story.id = :story',
            MutedEntrySql::buildNotMuted('member_entry', 'story.user_id'),
            ThreadRootSql::buildRootOnly('member_entry'),
            ...$conditions,
        ]);
    }

    /** @return list<int> the story's members the reader has not read, no newer than $until */
    public function unreadMemberIdsUpTo(TrendingStoryListQuery $query, \DateTimeImmutable $until): array
    {
        $qb = $this->projection->unreadEntriesQueryBuilder($query->userId)
            ->select('e.id')
            ->andWhere('e.dates.effectiveDate <= :until')
            ->setParameter('until', $until)
            ->setParameter('story', $query->storyId);
        $this->restrictToRootMembers($qb);

        return $this->projection->scalarIds($qb);
    }

    /**
     * When each given entry joined the story: the latest join among it and the collapsed copies and cross-posts the
     * reader sees.
     *
     * @param list<int> $entryIds
     *
     * @return array<int, \DateTimeImmutable>
     */
    public function joinedAtByEntry(TrendingStoryListQuery $query, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $latestJoinByKey = [];
        foreach ($this->findSubscribedMemberJoins($query) as $member) {
            foreach (self::buildCollapseKeys($member) as $key) {
                $latestJoinByKey[$key] = max($latestJoinByKey[$key] ?? $member['joinedAt'], $member['joinedAt']);
            }
        }

        $joinedAt = [];
        foreach ($this->findCollapseKeyRows($entryIds) as $entry) {
            $joins = array_intersect_key($latestJoinByKey, array_flip(self::buildCollapseKeys($entry)));
            if ($joins !== []) {
                $joinedAt[(int) $entry['id']] = max($joins);
            }
        }

        return $joinedAt;
    }

    /**
     * @return list<array{
     *     id: int|string, urlHash: ?string, itemId: int|string|null, crossPostHash: ?string,
     *     joinedAt: \DateTimeImmutable,
     * }>
     */
    private function findSubscribedMemberJoins(TrendingStoryListQuery $query): array
    {
        $subscribedMembers = $this->getEntityManager()->createQueryBuilder()
            ->from(TrendingStoryEntry::class, 'joined')
            ->join('joined.entry', 'e')
            ->join(Subscription::class, 's', 'ON', 's.feed = e.feed AND s.user = :user');
        /**
         * @var list<array{
         *     id: int|string, urlHash: ?string, itemId: int|string|null, crossPostHash: ?string,
         *     joinedAt: \DateTimeImmutable,
         * }> $rows
         */
        $rows = CollapseKeyDql::project($subscribedMembers)
            ->addSelect('joined.joinedAt AS joinedAt')
            ->andWhere('joined.story = :story')
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->setParameter('user', $query->userId)
            ->setParameter('story', $query->storyId)
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /**
     * @param non-empty-list<int> $entryIds
     *
     * @return list<array{id: int|string, urlHash: ?string, itemId: int|string|null, crossPostHash: ?string}>
     */
    private function findCollapseKeyRows(array $entryIds): array
    {
        /** @var list<array{id: int|string, urlHash: ?string, itemId: int|string|null, crossPostHash: ?string}> $rows */
        $rows = CollapseKeyDql::project($this->createQueryBuilder('e'))
            ->andWhere('e.id IN (:entryIds)')
            ->setParameter('entryIds', $entryIds)
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /**
     * @param array{id: int|string, urlHash: ?string, itemId: int|string|null, crossPostHash: ?string} $row
     *
     * @return list<string>
     */
    private static function buildCollapseKeys(array $row): array
    {
        return [
            'entry:' . $row['id'],
            ...CollapseKeyDql::buildKeys($row['urlHash'], $row['itemId'], $row['crossPostHash']),
        ];
    }

    /**
     * One row per story and member, the story as `followed.story`; a copy is hidden only inside its own story.
     *
     * @param non-empty-list<int> $storyIds
     */
    private function restrictToMembersByStory(QueryBuilder $qb, int $userId, array $storyIds): void
    {
        $qb->join(TrendingStoryEntry::class, 'followed', 'ON', 'followed.entry = e')
            ->andWhere('followed.story IN (:stories)')
            ->setParameter('stories', $storyIds, ArrayParameterType::INTEGER);
        ThreadRootDql::restrict($qb, EntryAliases::primary());
        MutedEntryDql::restrict($qb, EntryAliases::primary());
        $this->collapse->apply(
            $qb,
            CollapseScope::fromScope(static function (QueryBuilder $copies, EntryAliases $aliases): void {
                self::restrictToStory($copies, $aliases, 'followed.story');
            }),
            $userId,
        );
    }

    private function restrictToRootMembers(QueryBuilder $qb): void
    {
        $this->applyMembership($qb, EntryAliases::primary());
        ThreadRootDql::restrict($qb, EntryAliases::primary());
    }

    /** On the primary alias and inside the collapse subquery alike, or a collapsed copy punches a hole in the page. */
    private function applyMembership(QueryBuilder $qb, EntryAliases $aliases): void
    {
        self::restrictToStory($qb, $aliases, ':story');
    }

    private static function restrictToStory(QueryBuilder $qb, EntryAliases $aliases, string $story): void
    {
        $member = 'storyMember' . ucfirst($aliases->entry);
        $qb->andWhere(\sprintf(
            'EXISTS (SELECT 1 FROM %1$s %2$s WHERE %2$s.entry = %3$s AND %2$s.story = %4$s)',
            TrendingStoryEntry::class,
            $member,
            $aliases->entry,
            $story,
        ));
        MutedEntryDql::restrict($qb, $aliases);
    }
}
