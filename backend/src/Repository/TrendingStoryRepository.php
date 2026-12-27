<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TrendingStory;
use App\Enum\FeedLanguage;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Exception\TrendingStoryNotFoundException;
use App\Service\Curation\Trending\Model\NewSourcesModel;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ReaderWindowModel;
use App\Service\Curation\Trending\Model\ShownEntriesModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\StoryHeadlineModel;
use App\Service\Curation\Trending\Model\StoryLifespanModel;
use App\Service\Curation\Trending\Model\StoryTitleCutoffsModel;
use App\Service\Curation\Trending\Support\HeadlineBody;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The per-reader reads of the Trending snapshot (#2017).
 *
 * @extends ServiceEntityRepository<TrendingStory>
 */
final class TrendingStoryRepository extends ServiceEntityRepository
{
    /** A story is shown only when this many article sources (sites, else feeds), or this many sites in all, carry it. */
    private const int MINIMUM_ARTICLE_SOURCES = 2;

    private const array VISIBILITY_TYPES = [
        'user' => ParameterType::INTEGER,
        'minimum' => ParameterType::INTEGER,
        'minimumArticleSources' => ParameterType::INTEGER,
        'shorterWindowStoryIds' => ArrayParameterType::INTEGER,
        'shorterWindowStart' => Types::DATETIME_IMMUTABLE,
        'risingSince' => Types::DATETIME_IMMUTABLE,
    ];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrendingStory::class);
    }

    /**
     * The stories the reader is shown, leaving out those they hid: rising ones first, then most article sources
     * (sites, or feeds for members without one), then most sharing accounts, then newest.
     *
     * @return list<RankedStoryModel>
     */
    public function rankedForUser(ReaderWindowModel $reader, int $limit): array
    {
        $newSources = '(coverage + sharing_accounts - settled_sources)';
        /**
         * @var list<array{
         *     story_id: int|string,
         *     coverage: int|string,
         *     sharing_accounts: int|string,
         *     new_sources: int|string,
         *     last_seen: string,
         *     first_joined_at: string,
         *     last_joined_at: string,
         * }> $rows
         */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            // MariaDB rejects an aggregate's alias inside an ORDER BY expression (1247); the outer query sees columns.
            \sprintf(
                'SELECT visible.*, %1$s AS new_sources FROM (%2$s) visible'
                . ' ORDER BY %1$s >= %3$d DESC, coverage DESC,'
                . ' sharing_accounts DESC, last_seen DESC, story_id DESC LIMIT %4$d',
                $newSources,
                self::visibleStories($reader) . self::visibleCoverage(),
                TrendingWindow::RISING_SOURCES,
                $limit,
            ),
            self::visibilityParameters($reader),
            self::VISIBILITY_TYPES,
        );

        return array_map(
            static fn (array $row): RankedStoryModel => new RankedStoryModel(
                (int) $row['story_id'],
                (int) $row['coverage'] + (int) $row['sharing_accounts'],
                NaiveUtc::parse($row['last_seen']),
                new StoryLifespanModel(
                    NaiveUtc::parse($row['first_joined_at']),
                    NaiveUtc::parse($row['last_joined_at']),
                ),
                new NewSourcesModel((int) $row['new_sources'], $reader->risingSince),
            ),
            $rows,
        );
    }

    /**
     * @param list<int> $storyIds
     *
     * @return array<int, StoryHeadingModel> the stories that have a title
     */
    public function findHeadings(array $storyIds): array
    {
        if ($storyIds === []) {
            return [];
        }

        /** @var list<array{id: int|string, title: string, synopsis: string|null}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT story.id, ' . TrendingStoryTitleSql::STORED . ' AS title,'
            . ' story.llm_synopsis AS synopsis FROM trending_story story'
            . ' WHERE story.id IN (:storyIds) AND ' . TrendingStoryTitleSql::STORED . ' IS NOT NULL',
            ['storyIds' => $storyIds],
            ['storyIds' => ArrayParameterType::INTEGER],
        );

        $headings = [];
        foreach ($rows as $row) {
            $headings[(int) $row['id']] = new StoryHeadingModel($row['title'], $row['synopsis']);
        }

        return $headings;
    }

    /**
     * The newest headline of each outlet in the story, or without one, each story card it shares, newest share first.
     *
     * @return list<StoryHeadlineModel>
     */
    public function findMemberHeadlines(int $storyId, int $limit): array
    {
        $outletHeadlines = $this->findOutletHeadlines($storyId, $limit);

        return $outletHeadlines !== [] ? $outletHeadlines : $this->findCardHeadlines($storyId, $limit);
    }

    /**
     * The user's stories seen at or after $seenSince that are untitled and last tried before the retry cutoff, or
     * titled before the re-title cutoff and doubled since, each with the moment it became due: its last attempt plus
     * the wait for its state (retry when untitled, re-title when titled), or its first_seen when never tried.
     *
     * @return array<int, \DateTimeImmutable> by story id, ascending
     */
    public function findStoriesDueForTitle(
        int $userId,
        StoryTitleCutoffsModel $cutoffs,
        \DateTimeImmutable $seenSince,
    ): array {
        /** @var list<array{id: int|string, untitled: int|string, first_seen: string, attempted_at: ?string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT story.id, story.first_seen, story.llm_title_attempted_at AS attempted_at,'
            . ' CASE WHEN story.llm_title IS NULL THEN 1 ELSE 0 END AS untitled'
            . ' FROM trending_story story WHERE story.user_id = :user AND story.last_seen >= :seenSince'
            . ' AND ((story.llm_title IS NULL AND (story.llm_title_attempted_at IS NULL'
            . ' OR story.llm_title_attempted_at <= :retryBefore))'
            . ' OR (story.llm_title IS NOT NULL AND story.llm_title_attempted_at <= :retitleBefore'
            . ' AND ' . self::buildMemberCount('story.id') . ' >= story.llm_title_member_count * 2))'
            . ' ORDER BY story.id',
            [
                'user' => $userId,
                'retryBefore' => $cutoffs->retryBefore,
                'retitleBefore' => $cutoffs->retitleBefore,
                'seenSince' => $seenSince,
            ],
            [
                'user' => ParameterType::INTEGER,
                'retryBefore' => Types::DATETIME_IMMUTABLE,
                'retitleBefore' => Types::DATETIME_IMMUTABLE,
                'seenSince' => Types::DATETIME_IMMUTABLE,
            ],
        );
        $dueSince = [];
        foreach ($rows as $row) {
            $wait = (int) $row['untitled'] === 1 ? $cutoffs->retryAfter : $cutoffs->retitleAfter;
            $dueSince[(int) $row['id']] = $row['attempted_at'] === null
                ? NaiveUtc::parse($row['first_seen'])
                : NaiveUtc::parse($row['attempted_at'])->add($wait);
        }

        return $dueSince;
    }

    public function recordHeading(int $storyId, StoryHeadingModel $heading, \DateTimeImmutable $attemptedAt): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE trending_story SET llm_title = :title, llm_synopsis = :synopsis,'
            . ' llm_title_member_count = ' . self::buildMemberCount(':story') . ','
            . ' llm_title_attempted_at = :attemptedAt WHERE id = :story',
            [
                'title' => $heading->title,
                'synopsis' => $heading->synopsis,
                'attemptedAt' => $attemptedAt,
                'story' => $storyId,
            ],
            ['attemptedAt' => Types::DATETIME_IMMUTABLE, 'story' => ParameterType::INTEGER],
        );
    }

    public function recordTitleAttempt(int $storyId, \DateTimeImmutable $attemptedAt): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE trending_story SET llm_title_attempted_at = :attemptedAt WHERE id = :story',
            ['attemptedAt' => $attemptedAt, 'story' => $storyId],
            ['attemptedAt' => Types::DATETIME_IMMUTABLE, 'story' => ParameterType::INTEGER],
        );
    }

    public function requireOwnedBy(int $userId, int $storyId): void
    {
        $found = $this->getEntityManager()->getConnection()
            ->fetchOne('SELECT 1 FROM trending_story WHERE id = ? AND user_id = ?', [$storyId, $userId]);
        if ($found === false) {
            throw new TrendingStoryNotFoundException(
                \sprintf('User %d has no Trending story with id %d.', $userId, $storyId),
            );
        }
    }

    /** @param list<int> $storyIds */
    public function shownEntriesByStory(TrendingWindow $window, array $storyIds): ShownEntriesModel
    {
        if ($storyIds === []) {
            return new ShownEntriesModel([]);
        }

        /** @var list<array{story_id: int|string, entry_id: int|string, url_hash: string|null}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT shown.story_id, shown.entry_id, ' . LinkLandingSql::URL_HASH . ' AS url_hash'
            . ' FROM trending_story_entry shown'
            . ' JOIN feed shown_feed ON shown_feed.id = shown.feed_id'
            . ' JOIN entry shown_entry ON shown_entry.id = shown.entry_id'
            . ' LEFT JOIN shared_link link ON link.id = shown.shared_link_id'
            . LinkLandingSql::JOIN
            . ' WHERE shown.story_id IN (:storyIds) AND ' . TrendingPlacementSql::buildPlacedCondition($window, 'shown')
            . ' AND (shown_feed.network IS NULL OR shown.article_site IS NOT NULL)'
            . ' AND ' . ThreadRootSql::buildRootOnly('shown_entry'),
            ['storyIds' => $storyIds],
            ['storyIds' => ArrayParameterType::INTEGER],
        );

        $linkHashes = [];
        foreach ($rows as $row) {
            $linkHashes[(int) $row['story_id']][(int) $row['entry_id']] = $row['url_hash'];
        }

        return new ShownEntriesModel($linkHashes);
    }

    /**
     * @param list<int> $storyIds
     *
     * @return list<int> the stories one of whose entries in the window, social ones included, the reader opened
     */
    public function viewedStoryIds(int $userId, TrendingWindow $window, array $storyIds): array
    {
        if ($storyIds === []) {
            return [];
        }

        /** @var list<int|string> $viewed */
        $viewed = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT opened.story_id FROM trending_story_entry opened'
            . ' JOIN entry opened_entry ON opened_entry.id = opened.entry_id'
            . ' JOIN entry_state reading ON reading.entry_id = opened.entry_id'
            . ' AND reading.user_id = :user AND reading.is_viewed = 1'
            . ' WHERE opened.story_id IN (:storyIds) AND ' . ThreadRootSql::buildRootOnly('opened_entry')
            . ' AND ' . TrendingPlacementSql::buildPlacedCondition($window, 'opened'),
            ['user' => $userId, 'storyIds' => $storyIds],
            ['user' => ParameterType::INTEGER, 'storyIds' => ArrayParameterType::INTEGER],
        );

        return array_map(static fn (int|string $storyId): int => (int) $storyId, $viewed);
    }

    /** @return list<StoryHeadlineModel> */
    private function findOutletHeadlines(int $storyId, int $limit): array
    {
        /** @var list<array{title: string, title_derived: bool|int|string, summary: string|null, feed_title: string|null, language: string|null}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            \sprintf(
                'SELECT entry.title, entry.title_derived, SUBSTR(entry.summary, 1, %d) AS summary,'
                . ' feed.title AS feed_title, COALESCE(entry.language, feed.language) AS language'
                . ' FROM trending_story_entry member'
                . ' JOIN trending_story story ON story.id = member.story_id'
                . ' JOIN entry ON entry.id = member.entry_id'
                . ' JOIN feed ON feed.id = member.feed_id AND feed.network IS NULL'
                . ' WHERE member.story_id = :story AND %s AND %s'
                . ' AND NOT EXISTS (SELECT 1 FROM trending_story_entry sibling'
                . ' JOIN entry newer ON newer.id = sibling.entry_id'
                . ' WHERE sibling.story_id = member.story_id AND sibling.feed_id = member.feed_id AND %s AND %s'
                . ' AND (newer.effective_date > entry.effective_date'
                . ' OR (newer.effective_date = entry.effective_date AND newer.id > entry.id)))'
                . ' ORDER BY entry.effective_date DESC, entry.id DESC LIMIT %d',
                HeadlineBody::SOURCE_CHARACTERS,
                MutedEntrySql::buildNotMuted('entry', 'story.user_id'),
                ThreadRootSql::buildRootOnly('entry'),
                MutedEntrySql::buildNotMuted('newer', 'story.user_id'),
                ThreadRootSql::buildRootOnly('newer'),
                $limit,
            ),
            ['story' => $storyId],
            ['story' => ParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): StoryHeadlineModel => new StoryHeadlineModel(
                $row['title'],
                (bool) (int) $row['title_derived']
                    ? HeadlineBody::bodyAfterTitle($row['title'], $row['summary'], HeadlineBody::EXCERPT_LENGTH)
                    : HeadlineBody::body($row['summary'], HeadlineBody::EXCERPT_LENGTH),
                $row['feed_title'],
                $row['language'] === null ? null : FeedLanguage::from($row['language']),
            ),
            $rows,
        );
    }

    /** @return list<StoryHeadlineModel> */
    private function findCardHeadlines(int $storyId, int $limit): array
    {
        /** @var list<array{title: string, description: string|null, language: string|null}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            \sprintf(
                'SELECT link.title, SUBSTR(link.description, 1, %d) AS description, link.language'
                . ' FROM (SELECT member.shared_link_id, MAX(entry.effective_date) AS newest_share'
                . ' FROM trending_story_entry member JOIN entry ON entry.id = member.entry_id'
                . ' JOIN trending_story story ON story.id = member.story_id'
                . ' WHERE member.story_id = :story AND member.article_site IS NOT NULL'
                . ' AND member.shared_link_id IS NOT NULL AND %s AND %s GROUP BY member.shared_link_id) card'
                . ' JOIN shared_link link ON link.id = card.shared_link_id'
                . ' ORDER BY card.newest_share DESC, link.id DESC LIMIT %d',
                HeadlineBody::SOURCE_CHARACTERS,
                MutedEntrySql::buildNotMuted('entry', 'story.user_id'),
                ThreadRootSql::buildRootOnly('entry'),
                $limit,
            ),
            ['story' => $storyId],
            ['story' => ParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): StoryHeadlineModel => new StoryHeadlineModel(
                $row['title'],
                HeadlineBody::body($row['description'], HeadlineBody::BODY_LENGTH),
                null,
                $row['language'] === null ? null : FeedLanguage::from($row['language']),
            ),
            $rows,
        );
    }

    /** A cross-post group, else the copies of one item, else an entry counts once; SQLite's CONCAT never yields NULL. */
    private static function buildMemberCount(string $storyId): string
    {
        return '(SELECT COUNT(DISTINCT COALESCE(member_item.cross_post_hash,'
            . " CASE WHEN member_entry.canonical_item_id IS NULL THEN CONCAT('e', member.entry_id)"
            . " ELSE CONCAT('i', member_entry.canonical_item_id) END))"
            . ' FROM trending_story_entry member JOIN entry member_entry ON member_entry.id = member.entry_id'
            . ' LEFT JOIN canonical_item member_item ON member_item.id = member_entry.canonical_item_id'
            . ' WHERE member.story_id = ' . $storyId . ' AND ' . ThreadRootSql::buildRootOnly('member_entry') . ')';
    }

    /**
     * The reader's stories of the window, counting their members in it, an article once and a post by its account,
     * leaving out those they hid or a shorter window shows them in full; an `AND` on `story`, then visibleCoverage().
     * MySQL 8.4 drops rows when the hide test is a NOT EXISTS beside the placement semijoin: keep the LEFT JOIN.
     */
    private static function visibleStories(ReaderWindowModel $reader): string
    {
        return 'SELECT story.id AS story_id, story.last_seen, story.first_joined_at, story.last_joined_at,'
            . ' ' . TrendingSourcesSql::articleSites() . ' AS coverage,'
            . ' ' . TrendingSourcesSql::sharingAccounts() . ' AS sharing_accounts,'
            . ' ' . TrendingSourcesSql::settledSources() . ' AS settled_sources'
            . TrendingSourcesSql::MEMBERS
            . ' LEFT JOIN trending_story_hide hidden ON hidden.story_id = story.id AND hidden.user_id = :user'
            . ' WHERE ' . implode(' AND ', [
                'story.user_id = :user',
                'hidden.story_id IS NULL',
                ...self::visibleMember('member_entry'),
                TrendingPlacementSql::buildPlacedCondition($reader->window, 'story_member'),
                ...TrendingSourcesSql::noEarlierCopies($reader->window),
                ...self::notShownInAShorterWindow($reader),
            ]);
    }

    /**
     * A story a shorter window shows stays when one of its members here predates that window, as a saga's earlier
     * events do (D41). Without the null guard an empty list would expand to `NOT IN (NULL)`, leaving every story out.
     *
     * @return list<string>
     */
    private static function notShownInAShorterWindow(ReaderWindowModel $reader): array
    {
        if ($reader->shorterWindowStories === null) {
            return [];
        }

        return ['(story.id NOT IN (:shorterWindowStoryIds) OR EXISTS (SELECT 1 FROM trending_story_placement earlier'
            . ' JOIN entry earlier_entry ON earlier_entry.id = earlier.entry_id'
            . \sprintf(' WHERE earlier.story_id = story.id AND earlier.time_window = \'%s\'', $reader->window->value)
            . ' AND earlier_entry.effective_date < :shorterWindowStart'
            . ' AND ' . implode(' AND ', self::visibleMember('earlier_entry')) . '))'];
    }

    /**
     * @return array{shorterWindowStoryIds: list<int>, shorterWindowStart: \DateTimeImmutable}|array{}
     */
    private static function shorterWindowParameters(ReaderWindowModel $reader): array
    {
        if ($reader->shorterWindowStories === null) {
            return [];
        }

        return [
            'shorterWindowStoryIds' => $reader->shorterWindowStories->storyIds,
            'shorterWindowStart' => $reader->shorterWindowStories->windowStart,
        ];
    }

    /**
     * @return list<string> what lets an entry of a story count for its reader
     */
    private static function visibleMember(string $entryAlias): array
    {
        return [
            MutedEntrySql::buildNotMuted($entryAlias, 'story.user_id'),
            ThreadRootSql::buildRootOnly($entryAlias),
        ];
    }

    /**
     * At least the reader's threshold of sources (`coverage` + `sharing_accounts`), and two article sources
     * (`coverage`: sites, or feeds for members without one) or two sites in all.
     */
    private static function visibleCoverage(): string
    {
        return ' GROUP BY story.id, story.last_seen, story.first_joined_at, story.last_joined_at'
            . ' HAVING (coverage + sharing_accounts) >= :minimum'
            . ' AND (coverage >= :minimumArticleSources'
            . ' OR COUNT(DISTINCT story_member.article_site) >= :minimumArticleSources)';
    }

    /**
     * @return array<string, mixed>
     */
    private static function visibilityParameters(ReaderWindowModel $reader): array
    {
        return [
            'user' => $reader->userId,
            'minimum' => $reader->minimumOutlets,
            'minimumArticleSources' => self::MINIMUM_ARTICLE_SOURCES,
            'risingSince' => $reader->risingSince,
        ] + self::shorterWindowParameters($reader);
    }
}
