<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Entity\EntryGuid;
use App\Service\Foundation\Url\EntryUrlHash;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Social\BlueskyPost\BlueskyEntryIdentityUrl;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Thread posts become continuation entries and the reply parent's address becomes a parent id (#2658). The rows
 * are written while up() runs, so the drops queued after them see the moved link cards. SQLite rebuilds link_card,
 * which has no trigger, and drops entry.reply_parent in place, so entry keeps its FTS5 triggers.
 */
final class Version20261204130000 extends AbstractMigration
{
    private const int BATCH = 500;
    private const string THREAD_POST_KEY = 'FK_A7530A7AFA33EB65';

    private EntryUrlHash $entryUrlHash;

    public function getDescription(): string
    {
        return 'Thread posts become continuation entries; drop thread_post and entry.reply_parent (#2658).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$schema->hasTable('thread_post'), 'thread_post is already gone.');
        $this->abortIfUnsupportedPlatform();

        $this->entryUrlHash = new EntryUrlHash(new UrlNormalizer(), [new BlueskyEntryIdentityUrl()]);
        $this->linkReplyParents();
        $this->foldThreadPosts();
        $this->connection->executeStatement('DELETE FROM link_card WHERE thread_post_id IS NOT NULL');

        if ($this->isMySql()) {
            $this->addSql('ALTER TABLE link_card DROP FOREIGN KEY ' . self::THREAD_POST_KEY);
            $this->addSql('ALTER TABLE link_card DROP COLUMN thread_post_id');
            $this->addSql('DROP TABLE thread_post');
            $this->addSql('ALTER TABLE entry DROP COLUMN reply_parent, ALGORITHM=INSTANT');

            return;
        }

        $this->rebuildSqliteLinkCards();
        $this->addSql('DROP TABLE thread_post');
        $this->addSql('ALTER TABLE entry DROP COLUMN reply_parent');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The thread post copies are gone; their entries stay.');
    }

    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function linkReplyParents(): void
    {
        $lastId = 0;
        do {
            $replies = $this->connection->fetchAllAssociative(
                'SELECT id, feed_id, author, reply_parent FROM entry'
                . ' WHERE reply_parent IS NOT NULL AND parent_id IS NULL AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                [$lastId],
            );
            $wanted = [];
            foreach ($replies as $reply) {
                $lastId = (int) $reply['id'];
                $hash = $this->entryUrlHash->hashEntryUrl($reply['reply_parent'], $reply['reply_parent']);
                if ($hash !== null) {
                    $wanted[$lastId] = self::buildAuthorKey($reply['feed_id'], $reply['author'], $hash);
                }
            }
            $this->updateParents($this->findReplyParents($wanted));
        } while (\count($replies) === self::BATCH);
    }

    /**
     * @param array<int, string> $wanted the feed, author and parent hash key, by reply id
     *
     * @return array<int, int> the parent id, by reply id
     */
    private function findReplyParents(array $wanted): array
    {
        if ($wanted === []) {
            return [];
        }
        $hashes = array_values(array_unique(array_map(
            static fn (string $key): string => substr($key, strrpos($key, '|') + 1),
            $wanted,
        )));
        $candidates = [];
        foreach ($this->fetchByUrlHash($hashes) as $candidate) {
            $candidates[self::buildAuthorKey($candidate['feed_id'], $candidate['author'], $candidate['url_hash'])]
                ??= (int) $candidate['id'];
        }
        $parents = [];
        foreach ($wanted as $replyId => $key) {
            $parentId = $candidates[$key] ?? null;
            if ($parentId !== null && $parentId !== $replyId) {
                $parents[$replyId] = $parentId;
            }
        }

        return $parents;
    }

    private function foldThreadPosts(): void
    {
        $posts = $this->connection->fetchAllAssociative(
            'SELECT tp.id, tp.entry_id, tp.url, root.feed_id, feed.site_url FROM thread_post tp'
            . ' JOIN entry root ON root.id = tp.entry_id JOIN feed ON feed.id = root.feed_id'
            . ' ORDER BY tp.entry_id, tp.position',
        );
        $hashed = $this->hashThreadPosts($posts);
        $stored = $this->findStoredEntries($hashed);
        $chains = $this->buildChains($posts, $hashed, $stored);
        $this->insertContinuations($chains['created'], $hashed);
        $ids = $stored['ids'] + $this->findCreatedIds($chains['created'], $hashed);
        $this->updateParents(self::resolveLinks($chains['links'], $ids));
        $this->moveLinkCards($chains['created'], $ids);
    }

    /**
     * @param list<array<string, mixed>> $posts
     *
     * @return array<int, array{feedId: int, guidHash: string, urlHash: ?string}> by thread post id, the posts with an address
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
     * @return array{byGuid: array<string, string>, byUrl: array<string, string>, ids: array<string, int>}
     *   entry keys by feed and hash, and the id of each key
     */
    private function findStoredEntries(array $hashed): array
    {
        $stored = ['byGuid' => [], 'byUrl' => [], 'ids' => []];
        foreach (array_chunk($hashed, self::BATCH, true) as $batch) {
            foreach ($this->fetchByGuidHash($batch) as $entry) {
                $key = 'e' . $entry['id'];
                $stored['byGuid'][$entry['feed_id'] . '|' . $entry['guid_hash']] = $key;
                $stored['ids'][$key] = (int) $entry['id'];
            }
            $urlHashes = array_values(array_filter(array_column($batch, 'urlHash')));
            foreach ($this->fetchByUrlHash($urlHashes) as $entry) {
                $key = 'e' . $entry['id'];
                $stored['byUrl'][$entry['feed_id'] . '|' . $entry['url_hash']] ??= $key;
                $stored['ids'][$key] = (int) $entry['id'];
            }
        }

        return $stored;
    }

    /**
     * Walks each root's posts in order: a post without an address ends its chain, and so does one that names its
     * own root or the post before it.
     *
     * @param list<array<string, mixed>>                                                         $posts
     * @param array<int, array{feedId: int, guidHash: string, urlHash: ?string}>                  $hashed
     * @param array{byGuid: array<string, string>, byUrl: array<string, string>, ids: array<string, int>} $stored
     *
     * @return array{created: array<int, string>, links: array<string, string>} the entry key each creating post
     *   inserts, and each entry key's parent key
     */
    private function buildChains(array $posts, array $hashed, array $stored): array
    {
        ['byGuid' => $byGuid, 'byUrl' => $byUrl] = $stored;
        $created = [];
        $links = [];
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
            ['guidHash' => $guidHash, 'urlHash' => $urlHash] = $hashed[$postId];
            $guidKey = $post['feed_id'] . '|' . $guidHash;
            $urlKey = $urlHash === null ? null : $post['feed_id'] . '|' . $urlHash;
            $key = $byGuid[$guidKey] ?? ($urlKey === null ? null : $byUrl[$urlKey] ?? null);
            if ($key === 'e' . $rootId || $key === $previous) {
                $previous = null;
                continue;
            }
            if ($key === null) {
                $key = 'n' . $guidKey;
                $created[$postId] = $key;
                $byGuid[$guidKey] = $key;
                if ($urlKey !== null) {
                    $byUrl[$urlKey] = $key;
                }
            }
            $links[$key] ??= $previous;
            $previous = $key;
        }

        return ['created' => $created, 'links' => $links];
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
            $batch = array_intersect_key($hashed, array_flip($postIds));
            foreach ($this->fetchByGuidHash($batch) as $entry) {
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
     * Moves the cards of each creating post onto its new entry, renumbered from 0 as LinkCardRepository::append
     * numbers a fresh entry's cards.
     *
     * @param array<int, string> $created
     * @param array<string, int> $ids
     */
    private function moveLinkCards(array $created, array $ids): void
    {
        foreach (array_chunk(array_keys($created), self::BATCH) as $postIds) {
            $cards = $this->connection->fetchAllAssociative(
                'SELECT id, thread_post_id FROM link_card WHERE thread_post_id IN (?) ORDER BY thread_post_id, position',
                [$postIds],
                [ArrayParameterType::INTEGER],
            );
            if ($cards === []) {
                continue;
            }
            $entryCases = [];
            $positionCases = [];
            $entryParameters = [];
            $positionParameters = [];
            $positions = [];
            foreach ($cards as $card) {
                $postId = (int) $card['thread_post_id'];
                $positions[$postId] = ($positions[$postId] ?? -1) + 1;
                $entryCases[] = 'WHEN ? THEN ?';
                $positionCases[] = 'WHEN ? THEN ?';
                array_push($entryParameters, (int) $card['id'], $ids[$created[$postId]]);
                array_push($positionParameters, (int) $card['id'], $positions[$postId]);
            }
            $cardIds = array_map(static fn (array $card): int => (int) $card['id'], $cards);
            $this->connection->executeStatement(
                'UPDATE link_card SET entry_id = CASE id ' . implode(' ', $entryCases) . ' END,'
                . ' position = CASE id ' . implode(' ', $positionCases) . ' END, thread_post_id = NULL'
                . ' WHERE id IN (' . self::buildPlaceholders($cardIds) . ')',
                [...$entryParameters, ...$positionParameters, ...$cardIds],
            );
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
            'SELECT id, feed_id, guid_hash FROM entry WHERE feed_id IN (?) AND guid_hash IN (?)',
            [array_values(array_unique(array_column($batch, 'feedId'))), array_values(array_unique(array_column($batch, 'guidHash')))],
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
            'SELECT id, feed_id, author, url_hash FROM entry WHERE url_hash IN (?) ORDER BY id',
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

    /** @param array<int, int> $parents the parent id, by child id */
    private function updateParents(array $parents): void
    {
        foreach (array_chunk($parents, self::BATCH, true) as $batch) {
            $cases = [];
            $parameters = [];
            $types = [];
            foreach ($batch as $childId => $parentId) {
                $cases[] = 'WHEN ? THEN ?';
                array_push($parameters, $childId, $parentId);
                array_push($types, ParameterType::INTEGER, ParameterType::INTEGER);
            }
            $ids = array_keys($batch);
            $this->connection->executeStatement(
                'UPDATE entry SET parent_id = CASE id ' . implode(' ', $cases) . ' END'
                . ' WHERE parent_id IS NULL AND id IN (' . self::buildPlaceholders($ids) . ')',
                [...$parameters, ...$ids],
                [...$types, ...array_fill(0, \count($ids), ParameterType::INTEGER)],
            );
        }
    }

    /** @param list<int> $values */
    private static function buildPlaceholders(array $values): string
    {
        return implode(', ', array_fill(0, \count($values), '?'));
    }

    private static function buildAuthorKey(mixed $feedId, mixed $author, string $hash): string
    {
        return $feedId . '|' . $author . '|' . $hash;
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
