<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Entity\EntryGuid;
use App\Service\Foundation\Url\EntryUrlHash;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Social\BlueskyPost\BlueskyEntryIdentityUrl;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Thread posts become continuation entries and the reply parent's address becomes a parent id (#2658). The rows
 * are written while up() runs, so the drops queued after them see the moved link cards. MySQL runs it outside a
 * transaction, so every step finds what an earlier, failed run left and finishes it. SQLite rebuilds link_card,
 * which has no trigger, and drops entry.reply_parent in place, so entry keeps its FTS5 triggers.
 */
final class Version20261204130000 extends AbstractMigration
{
    private const int BATCH = 500;
    private const string THREAD_POST_KEY = 'FK_A7530A7AFA33EB65';

    private EntryUrlHash $entryUrlHash;

    /** @var array<int, int> the parent id, by child id, as stored plus every link this run writes */
    private array $parents = [];

    private bool $cardsNameThreadPosts = false;

    public function getDescription(): string
    {
        return 'Thread posts become continuation entries; drop thread_post and entry.reply_parent (#2658).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();
        $hasThreadPosts = $schema->hasTable('thread_post');
        $this->cardsNameThreadPosts = $schema->getTable('link_card')->hasColumn('thread_post_id');
        $hasReplyParents = $schema->getTable('entry')->hasColumn('reply_parent');
        $this->skipIf(
            !$hasThreadPosts && !$this->cardsNameThreadPosts && !$hasReplyParents,
            'The thread posts are already migrated.',
        );

        $this->entryUrlHash = new EntryUrlHash(new UrlNormalizer(), [new BlueskyEntryIdentityUrl()]);
        $this->parents = $this->readParents();
        if ($hasThreadPosts) {
            $this->foldThreadPosts();
        }
        if ($hasReplyParents) {
            $this->linkReplyParents();
        }
        $this->raiseSelfReplyCounts();
        if ($this->cardsNameThreadPosts) {
            $this->connection->executeStatement('DELETE FROM link_card WHERE thread_post_id IS NOT NULL');
        }
        $this->queueDrops($schema);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The thread post copies are gone; their entries stay.');
    }

    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** @return array<int, int> */
    private function readParents(): array
    {
        $parents = [];
        foreach ($this->connection->fetchAllNumeric('SELECT id, parent_id FROM entry WHERE parent_id IS NOT NULL') as $row) {
            $parents[(int) $row[0]] = (int) $row[1];
        }

        return $parents;
    }

    private function foldThreadPosts(): void
    {
        $posts = $this->connection->fetchAllAssociative(
            'SELECT tp.id, tp.entry_id, tp.url, root.feed_id, root.author, root.author_url, feed.site_url'
            . ' FROM thread_post tp JOIN entry root ON root.id = tp.entry_id JOIN feed ON feed.id = root.feed_id'
            . ' ORDER BY tp.entry_id, tp.position',
        );
        $hashed = $this->hashThreadPosts($posts);
        $stored = $this->findStoredEntries($hashed);
        $chains = self::buildChains($posts, $hashed, $stored);
        $this->insertContinuations($chains['created'], $hashed);
        $ids = $stored['ids'] + $this->findCreatedIds($chains['created'], $hashed);
        $this->writeParents(self::resolveLinks($chains['links'], $ids));
        if ($this->cardsNameThreadPosts) {
            $this->moveLinkCards(self::resolveTargets($chains['targets'], $ids));
        }
    }

    /**
     * @param list<array<string, mixed>> $posts
     *
     * @return array<int, array{feedId: int, guidHash: string, urlHash: ?string}> the posts with an address, by id
     */
    private function hashThreadPosts(array $posts): array
    {
        $hashed = [];
        foreach ($posts as $post) {
            if ($post['url'] !== null) {
                $hashed[(int) $post['id']] = [
                    'feedId' => (int) $post['feed_id'],
                    'guidHash' => EntryGuid::hashGuid($post['url']),
                    'urlHash' => $this->entryUrlHash->hashEntryUrlInFeed($post['url'], $post['url'], $post['site_url']),
                ];
            }
        }

        return $hashed;
    }

    /**
     * @param array<int, array{feedId: int, guidHash: string, urlHash: ?string}> $hashed
     *
     * @return array{byGuid: array<string, string>, byUrl: array<string, string>, ids: array<string, int>,
     *   authors: array<string, array{?string, ?string}>} entry keys by feed and hash, each key's id and author
     */
    private function findStoredEntries(array $hashed): array
    {
        $stored = ['byGuid' => [], 'byUrl' => [], 'ids' => [], 'authors' => []];
        foreach (array_chunk($hashed, self::BATCH, true) as $batch) {
            foreach ($this->fetchByGuidHash($batch) as $entry) {
                $key = 'e' . $entry['id'];
                $stored['byGuid'][$entry['feed_id'] . '|' . $entry['guid_hash']] = $key;
                $stored['ids'][$key] = (int) $entry['id'];
                $stored['authors'][$key] = [$entry['author'], $entry['author_url']];
            }
            $urlHashes = array_values(array_filter(array_column($batch, 'urlHash')));
            foreach ($this->fetchByUrlHash($urlHashes) as $entry) {
                $key = 'e' . $entry['id'];
                $stored['byUrl'][$entry['feed_id'] . '|' . $entry['url_hash']] ??= $key;
                $stored['ids'][$key] = (int) $entry['id'];
                $stored['authors'][$key] = [$entry['author'], $entry['author_url']];
            }
        }

        return $stored;
    }

    /**
     * Walks each root's posts in order. A post ends its chain when it has no address, names its own root or the
     * post before it, or names a stored entry by another author: that entry is left alone, and no copy is made.
     *
     * @param list<array<string, mixed>>                                                 $posts
     * @param array<int, array{feedId: int, guidHash: string, urlHash: ?string}>          $hashed
     * @param array{byGuid: array<string, string>, byUrl: array<string, string>, ids: array<string, int>,
     *   authors: array<string, array{?string, ?string}>} $stored
     *
     * @return array{created: array<int, string>, links: array<string, string>, targets: array<int, string>} the key
     *   each creating post inserts, each key's parent key, and the key each linked post resolved to
     */
    private static function buildChains(array $posts, array $hashed, array $stored): array
    {
        ['byGuid' => $byGuid, 'byUrl' => $byUrl, 'authors' => $authors] = $stored;
        $created = [];
        $links = [];
        $targets = [];
        $rootId = null;
        $previous = null;
        foreach ($posts as $post) {
            if ((int) $post['entry_id'] !== $rootId) {
                $rootId = (int) $post['entry_id'];
                $previous = 'e' . $rootId;
            }
            $postId = (int) $post['id'];
            if ($previous === null || !isset($hashed[$postId])) {
                $previous = null;
                continue;
            }
            $rootAuthor = [$post['author'], $post['author_url']];
            $guidKey = $post['feed_id'] . '|' . $hashed[$postId]['guidHash'];
            $urlKey = $hashed[$postId]['urlHash'] === null ? null : $post['feed_id'] . '|' . $hashed[$postId]['urlHash'];
            $key = $byGuid[$guidKey] ?? ($urlKey === null ? null : $byUrl[$urlKey] ?? null);
            if ($key === 'e' . $rootId || $key === $previous) {
                $previous = null;
                continue;
            }
            if ($key !== null && !self::isSameAuthor($authors[$key], $rootAuthor)) {
                $previous = null;
                continue;
            }
            if ($key === null) {
                $key = 'n' . $guidKey;
                $created[$postId] = $key;
                $authors[$key] = $rootAuthor;
                $byGuid[$guidKey] = $key;
                if ($urlKey !== null) {
                    $byUrl[$urlKey] = $key;
                }
            }
            $links[$key] ??= $previous;
            $targets[$postId] = $key;
            $previous = $key;
        }

        return ['created' => $created, 'links' => $links, 'targets' => $targets];
    }

    /**
     * @param array<int, string>                                                  $created
     * @param array<int, array{feedId: int, guidHash: string, urlHash: ?string}> $hashed
     */
    private function insertContinuations(array $created, array $hashed): void
    {
        foreach (array_chunk(array_keys($created), self::BATCH) as $postIds) {
            $guidCases = [];
            $urlCases = [];
            $guidParameters = [];
            $urlParameters = [];
            foreach ($postIds as $postId) {
                $guidCases[] = 'WHEN ? THEN ?';
                $urlCases[] = 'WHEN ? THEN ?';
                array_push($guidParameters, $postId, $hashed[$postId]['guidHash']);
                array_push($urlParameters, $postId, $hashed[$postId]['urlHash']);
            }
            $urlHash = 'CASE tp.id ' . implode(' ', $urlCases) . ' END';
            $this->connection->executeStatement(
                'INSERT INTO entry (guid, guid_hash, url, url_hash, article_hash, title, title_derived, author,'
                . ' author_url, author_avatar_url, content_html, media, published_at, created_at, effective_date,'
                . ' self_reply_count, feed_id)'
                . ' SELECT tp.url, CASE tp.id ' . implode(' ', $guidCases) . ' END, tp.url, ' . $urlHash . ','
                . ' CASE WHEN feed.network IS NULL THEN ' . $urlHash . " END, '', 0, root.author, root.author_url,"
                . ' root.author_avatar_url, tp.content_html, tp.media, tp.published_at,'
                . ' COALESCE(tp.published_at, root.created_at), COALESCE(tp.published_at, root.effective_date),'
                . ' 0, root.feed_id'
                . ' FROM thread_post tp JOIN entry root ON root.id = tp.entry_id JOIN feed ON feed.id = root.feed_id'
                . ' WHERE tp.id IN (' . self::buildPlaceholders($postIds) . ') ORDER BY tp.entry_id, tp.position',
                [...$guidParameters, ...$urlParameters, ...$urlParameters, ...$postIds],
            );
        }
    }

    /**
     * @param array<int, string>                                                  $created
     * @param array<int, array{feedId: int, guidHash: string, urlHash: ?string}> $hashed
     *
     * @return array<string, int> the id of each created entry key
     */
    private function findCreatedIds(array $created, array $hashed): array
    {
        $ids = [];
        foreach (array_chunk(array_keys($created), self::BATCH) as $postIds) {
            foreach ($this->fetchByGuidHash(array_intersect_key($hashed, array_flip($postIds))) as $entry) {
                $ids['n' . $entry['feed_id'] . '|' . $entry['guid_hash']] = (int) $entry['id'];
            }
        }

        return $ids;
    }

    /**
     * @param array<string, string> $links
     * @param array<string, int>    $ids
     *
     * @return array<int, int> the parent id, by child id
     */
    private static function resolveLinks(array $links, array $ids): array
    {
        $parents = [];
        foreach ($links as $child => $parent) {
            $parents[$ids[$child]] = $parent[0] === 'e' ? (int) substr($parent, 1) : $ids[$parent];
        }

        return $parents;
    }

    /**
     * @param array<int, string> $targets
     * @param array<string, int> $ids
     *
     * @return array<int, int> the entry id, by thread post id
     */
    private static function resolveTargets(array $targets, array $ids): array
    {
        return array_map(static fn (string $key): int => $ids[$key], $targets);
    }

    /**
     * A post's cards move onto its entry when that entry holds none, renumbered from 0 as LinkCardRepository::append
     * numbers a fresh entry's cards; an entry two roots share takes the first post's. Cards left behind are dropped.
     *
     * @param array<int, int> $targets the entry id, by thread post id
     */
    private function moveLinkCards(array $targets): void
    {
        $carded = $this->findCardedEntries(array_values(array_unique($targets)));
        $receiving = [];
        foreach ($targets as $postId => $entryId) {
            if (!isset($carded[$entryId])) {
                $receiving[$entryId] ??= $postId;
            }
        }
        $movers = array_flip($receiving);
        foreach (array_chunk(array_keys($movers), self::BATCH) as $postIds) {
            $cards = $this->connection->fetchAllAssociative(
                'SELECT id, thread_post_id FROM link_card WHERE thread_post_id IN (?) ORDER BY thread_post_id, position',
                [$postIds],
                [ArrayParameterType::INTEGER],
            );
            $entries = [];
            $positions = [];
            $next = [];
            foreach ($cards as $card) {
                $postId = (int) $card['thread_post_id'];
                $next[$postId] = ($next[$postId] ?? -1) + 1;
                $entries[(int) $card['id']] = $movers[$postId];
                $positions[(int) $card['id']] = $next[$postId];
            }
            $this->updateCards($entries, $positions);
        }
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, true> the entries among them that hold a card
     */
    private function findCardedEntries(array $entryIds): array
    {
        $carded = [];
        foreach (array_chunk($entryIds, self::BATCH) as $batch) {
            foreach ($this->connection->fetchFirstColumn(
                'SELECT DISTINCT entry_id FROM link_card WHERE entry_id IN (?)',
                [$batch],
                [ArrayParameterType::INTEGER],
            ) as $entryId) {
                $carded[(int) $entryId] = true;
            }
        }

        return $carded;
    }

    /**
     * @param array<int, int> $entries   the entry id, by card id
     * @param array<int, int> $positions the position, by card id
     */
    private function updateCards(array $entries, array $positions): void
    {
        if ($entries === []) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE link_card SET entry_id = ' . self::buildCase('id', $entries) . ', position = '
            . self::buildCase('id', $positions) . ', thread_post_id = NULL WHERE id IN ('
            . self::buildPlaceholders(array_keys($entries)) . ')',
            [...self::buildCaseParameters($entries), ...self::buildCaseParameters($positions), ...array_keys($entries)],
        );
    }

    private function linkReplyParents(): void
    {
        $lastId = 0;
        do {
            $replies = $this->connection->fetchAllAssociative(
                'SELECT id, feed_id, author, author_url, reply_parent FROM entry'
                . ' WHERE reply_parent IS NOT NULL AND parent_id IS NULL AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                [$lastId],
            );
            $wanted = [];
            foreach ($replies as $reply) {
                $lastId = (int) $reply['id'];
                $hash = $this->entryUrlHash->hashEntryUrl($reply['reply_parent'], $reply['reply_parent']);
                if ($hash !== null) {
                    $wanted[$lastId] = $reply + ['hash' => $hash];
                }
            }
            $this->writeParents($this->findReplyParents($wanted));
        } while (\count($replies) === self::BATCH);
    }

    /**
     * @param array<int, array<string, mixed>> $wanted each reply's row and parent hash, by reply id
     *
     * @return array<int, int> the parent id, by reply id
     */
    private function findReplyParents(array $wanted): array
    {
        $candidates = [];
        foreach ($this->fetchByUrlHash(array_column($wanted, 'hash')) as $candidate) {
            $candidates[$candidate['feed_id'] . '|' . $candidate['url_hash']][] = $candidate;
        }
        $parents = [];
        foreach ($wanted as $replyId => $reply) {
            foreach ($candidates[$reply['feed_id'] . '|' . $reply['hash']] ?? [] as $candidate) {
                $sameAuthor = self::isSameAuthor(
                    [$candidate['author'], $candidate['author_url']],
                    [$reply['author'], $reply['author_url']],
                );
                if ($sameAuthor && (int) $candidate['id'] !== $replyId) {
                    $parents[$replyId] = (int) $candidate['id'];
                    break;
                }
            }
        }

        return $parents;
    }

    /**
     * Writes the links that keep every chain open: a child that already has a parent, or one that would become its
     * own ancestor, keeps what it has.
     *
     * @param array<int, int> $proposed the parent id, by child id
     */
    private function writeParents(array $proposed): void
    {
        $accepted = array_filter($proposed, $this->acceptParent(...), ARRAY_FILTER_USE_BOTH);
        foreach (array_chunk($accepted, self::BATCH, true) as $batch) {
            $this->connection->executeStatement(
                'UPDATE entry SET parent_id = ' . self::buildCase('id', $batch)
                . ' WHERE parent_id IS NULL AND id IN (' . self::buildPlaceholders(array_keys($batch)) . ')',
                [...self::buildCaseParameters($batch), ...array_keys($batch)],
            );
        }
    }

    private function acceptParent(int $parentId, int $childId): bool
    {
        if (isset($this->parents[$childId])) {
            return false;
        }
        $seen = [];
        for ($ancestor = $parentId; $ancestor !== null; $ancestor = $this->parents[$ancestor] ?? null) {
            if ($ancestor === $childId || isset($seen[$ancestor])) {
                return false;
            }
            $seen[$ancestor] = true;
        }
        $this->parents[$childId] = $parentId;

        return true;
    }

    /** A root counts at least the replies its chain holds, on the canonical item when it has one, as the API reads it. */
    private function raiseSelfReplyCounts(): void
    {
        $depths = $this->computeRootDepths();
        foreach (array_chunk($depths, self::BATCH, true) as $batch) {
            $roots = $this->connection->fetchAllAssociative(
                'SELECT e.id, e.canonical_item_id, e.self_reply_count, item.self_reply_count AS item_count FROM entry e'
                . ' LEFT JOIN canonical_item item ON item.id = e.canonical_item_id WHERE e.id IN (?)',
                [array_keys($batch)],
                [ArrayParameterType::INTEGER],
            );
            $items = [];
            $entries = [];
            foreach ($roots as $root) {
                $depth = $batch[(int) $root['id']];
                if ($root['canonical_item_id'] !== null && (int) $root['item_count'] < $depth) {
                    $items[(int) $root['canonical_item_id']] = max($items[(int) $root['canonical_item_id']] ?? 0, $depth);
                } elseif ($root['canonical_item_id'] === null && (int) $root['self_reply_count'] < $depth) {
                    $entries[(int) $root['id']] = $depth;
                }
            }
            $this->updateSelfReplyCounts('canonical_item', $items);
            $this->updateSelfReplyCounts('entry', $entries);
        }
    }

    /** @return array<int, int> the deepest chain under each root, by root id */
    private function computeRootDepths(): array
    {
        $depths = [];
        foreach (array_keys($this->parents) as $childId) {
            $depth = 0;
            $seen = [];
            for ($node = $childId; isset($this->parents[$node]) && !isset($seen[$node]); $node = $this->parents[$node]) {
                $seen[$node] = true;
                ++$depth;
            }
            $depths[$node] = max($depths[$node] ?? 0, $depth);
        }

        return $depths;
    }

    /** @param array<int, int> $counts the count, by row id */
    private function updateSelfReplyCounts(string $table, array $counts): void
    {
        if ($counts === []) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE ' . $table . ' SET self_reply_count = ' . self::buildCase('id', $counts)
            . ' WHERE id IN (' . self::buildPlaceholders(array_keys($counts)) . ')',
            [...self::buildCaseParameters($counts), ...array_keys($counts)],
        );
    }

    private function queueDrops(Schema $schema): void
    {
        $cards = $schema->getTable('link_card');
        $dropsThreadPosts = $schema->hasTable('thread_post');
        $dropsReplyParent = $schema->getTable('entry')->hasColumn('reply_parent');
        if ($this->isMySql()) {
            if ($cards->hasForeignKey(self::THREAD_POST_KEY)) {
                $this->addSql('ALTER TABLE link_card DROP FOREIGN KEY ' . self::THREAD_POST_KEY);
            }
            if ($this->cardsNameThreadPosts) {
                $this->addSql('ALTER TABLE link_card DROP COLUMN thread_post_id');
            }
            if ($dropsThreadPosts) {
                $this->addSql('DROP TABLE thread_post');
            }
            if ($dropsReplyParent) {
                $this->addSql('ALTER TABLE entry DROP COLUMN reply_parent, ALGORITHM=INSTANT');
            }

            return;
        }

        if ($this->cardsNameThreadPosts) {
            $this->rebuildSqliteLinkCards();
        }
        if ($dropsThreadPosts) {
            $this->addSql('DROP TABLE thread_post');
        }
        if ($dropsReplyParent) {
            $this->addSql('ALTER TABLE entry DROP COLUMN reply_parent');
        }
    }

    /**
     * @param array<int, array{feedId: int, guidHash: string, urlHash: ?string}> $batch
     *
     * @return list<array<string, mixed>>
     */
    private function fetchByGuidHash(array $batch): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, feed_id, guid_hash, author, author_url FROM entry WHERE feed_id IN (?) AND guid_hash IN (?)',
            [
                array_values(array_unique(array_column($batch, 'feedId'))),
                array_values(array_unique(array_column($batch, 'guidHash'))),
            ],
            [ArrayParameterType::INTEGER, ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $hashes
     *
     * @return list<array<string, mixed>>
     */
    private function fetchByUrlHash(array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        return $this->connection->fetchAllAssociative(
            'SELECT id, feed_id, author, author_url, url_hash FROM entry WHERE url_hash IN (?) ORDER BY id',
            [array_values(array_unique($hashes))],
            [ArrayParameterType::STRING],
        );
    }

    private function rebuildSqliteLinkCards(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE link_card_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                position SMALLINT NOT NULL,
                entry_id INTEGER NOT NULL,
                shared_link_id INTEGER NOT NULL,
                CONSTRAINT FK_A7530A7ABA364942 FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE,
                CONSTRAINT FK_A7530A7A8C730EC6 FOREIGN KEY (shared_link_id) REFERENCES shared_link (id)
            )
            SQL);
        $this->addSql(
            'INSERT INTO link_card_new (id, position, entry_id, shared_link_id)'
            . ' SELECT id, position, entry_id, shared_link_id FROM link_card',
        );
        $this->addSql('DROP TABLE link_card');
        $this->addSql('ALTER TABLE link_card_new RENAME TO link_card');
        $this->addSql('CREATE UNIQUE INDEX uniq_link_card_entry_position ON link_card (entry_id, position)');
        $this->addSql('CREATE INDEX IDX_A7530A7ABA364942 ON link_card (entry_id)');
        $this->addSql('CREATE INDEX IDX_A7530A7A8C730EC6 ON link_card (shared_link_id)');
    }

    /** As EntryAuthor::isSameAs: profile addresses when both are known, else the names. */
    private static function isSameAuthor(array $one, array $other): bool
    {
        if ($one[1] !== null && $other[1] !== null) {
            return $one[1] === $other[1];
        }

        return $one[0] === $other[0];
    }

    /** @param array<int, int> $values the value, by id */
    private static function buildCase(string $column, array $values): string
    {
        return 'CASE ' . $column . ' ' . implode(' ', array_fill(0, \count($values), 'WHEN ? THEN ?')) . ' END';
    }

    /**
     * @param array<int, int> $values
     *
     * @return list<int>
     */
    private static function buildCaseParameters(array $values): array
    {
        $parameters = [];
        foreach ($values as $id => $value) {
            array_push($parameters, $id, $value);
        }

        return $parameters;
    }

    /** @param list<int> $values */
    private static function buildPlaceholders(array $values): string
    {
        return implode(', ', array_fill(0, \count($values), '?'));
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function abortIfUnsupportedPlatform(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
