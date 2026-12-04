<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Entity\EntryGuid;
use App\Tests\Support\EntryUrlHashes;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261204130000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261204130000Test extends TestCase
{
    private const string ROOT_URL = 'https://mastodon.example/@lars/100';
    private const string FIRST_REPLY = 'https://mastodon.example/@lars/101';
    private const string SECOND_REPLY = 'https://mastodon.example/@lars/102';
    private const string THIRD_REPLY = 'https://mastodon.example/@lars/103';
    private const int FEED = 1;
    private const int OTHER_FEED = 2;
    private const int ROOT = 10;

    private Connection $connection;
    private RecordingLogger $statementLog;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261204130000.php';
        $this->statementLog = new RecordingLogger();
        $configuration = new Configuration()->setMiddlewares([new Middleware($this->statementLog)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        foreach (self::buildPreMigrationSchema() as $statement) {
            $this->connection->executeStatement($statement);
        }
        $this->connection->executeStatement(
            "INSERT INTO feed (id, site_url, network) VALUES (1, 'https://mastodon.example/@lars', 'mastodon'),"
            . " (2, 'https://other.example/', 'mastodon'), (3, 'https://blog.example/', NULL)",
        );
        $this->connection->executeStatement("INSERT INTO shared_link (id) VALUES (1), (2), (3), (4)");
        $this->insertEntry(self::ROOT, self::FEED, self::ROOT_URL);
    }

    public function testAStoredDuplicateIsLinked(): void
    {
        $this->insertEntry(20, self::FEED, self::FIRST_REPLY);
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);
        $this->insertThreadPost(2, self::ROOT, 2, self::SECOND_REPLY);

        $this->migrateUp();

        self::assertSame(self::ROOT, $this->findParentId(20));
        self::assertSame(20, $this->findParentId($this->findEntryId(self::SECOND_REPLY)));
        self::assertSame(3, $this->countRows('SELECT COUNT(*) FROM entry'));
        self::assertFalse($this->connection->createSchemaManager()->tablesExist(['thread_post']));
    }

    public function testAStoredDuplicateIsFoundByItsGuidToo(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO entry (id, feed_id, guid, guid_hash, url, title, author, created_at) VALUES (20, 1, ?, ?, NULL, ?, ?, ?)',
            [self::FIRST_REPLY, EntryGuid::hashGuid(self::FIRST_REPLY), 'Stored', 'Lars', '2026-12-01 10:00:00'],
        );
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);

        $this->migrateUp();

        self::assertSame(self::ROOT, $this->findParentId(20));
        self::assertSame(2, $this->countRows('SELECT COUNT(*) FROM entry'));
    }

    public function testAThreadPostWithoutAnEntryBecomesOne(): void
    {
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY, '2026-12-02 08:30:00');
        $this->insertCard(1, self::ROOT, 0, 1, null);
        $this->insertCard(2, self::ROOT, 1, 2, 1);
        $this->insertCard(3, self::ROOT, 2, 3, 1);

        $this->migrateUp();

        $created = $this->connection->fetchAssociative(
            'SELECT guid, guid_hash, url, url_hash, title, title_derived, self_reply_count, author, author_url,'
            . ' author_avatar_url, content_html, media, published_at, created_at, effective_date, feed_id, parent_id'
            . ' FROM entry WHERE id <> ?',
            [self::ROOT],
        );
        self::assertSame([
            'guid' => self::FIRST_REPLY,
            'guid_hash' => EntryGuid::hashGuid(self::FIRST_REPLY),
            'url' => self::FIRST_REPLY,
            'url_hash' => EntryUrlHashes::production()->hashEntryUrl(self::FIRST_REPLY, self::FIRST_REPLY),
            'title' => '',
            'title_derived' => 0,
            'self_reply_count' => 0,
            'author' => 'Lars',
            'author_url' => 'https://mastodon.example/@lars',
            'author_avatar_url' => 'https://mastodon.example/lars.png',
            'content_html' => '<p>reply 1</p>',
            'media' => '[{"url":"https://media.example/1.jpg"}]',
            'published_at' => '2026-12-02 08:30:00',
            'created_at' => '2026-12-02 08:30:00',
            'effective_date' => '2026-12-02 08:30:00',
            'feed_id' => self::FEED,
            'parent_id' => self::ROOT,
        ], $created);
        $continuation = $this->findEntryId(self::FIRST_REPLY);
        self::assertSame(
            [[self::ROOT, 0, 1], [$continuation, 0, 2], [$continuation, 1, 3]],
            $this->connection->fetchAllNumeric('SELECT entry_id, position, shared_link_id FROM link_card ORDER BY id'),
        );
    }

    public function testAThreadPostWithoutADateTakesItsRootsDates(): void
    {
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);

        $this->migrateUp();

        self::assertSame(
            [null, '2026-12-01 09:00:00', '2026-12-01 09:30:00'],
            $this->connection->fetchNumeric(
                'SELECT published_at, created_at, effective_date FROM entry WHERE id = ?',
                [$this->findEntryId(self::FIRST_REPLY)],
            ),
        );
    }

    public function testAReplyParentInTheFeedIsLinked(): void
    {
        $this->insertEntry(20, self::FEED, self::FIRST_REPLY, replyParent: self::ROOT_URL);
        $this->insertEntry(21, self::OTHER_FEED, self::SECOND_REPLY, replyParent: self::ROOT_URL);
        $this->insertEntry(22, self::FEED, self::THIRD_REPLY, 'Someone else', replyParent: self::ROOT_URL);

        $this->migrateUp();

        self::assertSame(
            [self::ROOT => null, 20 => self::ROOT, 21 => null, 22 => null],
            $this->connection->fetchAllKeyValue('SELECT id, parent_id FROM entry ORDER BY id'),
        );
        self::assertNotContains('reply_parent', array_keys($this->connection->createSchemaManager()->listTableColumns('entry')));
    }

    public function testANullUrlThreadPostEndsItsChain(): void
    {
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);
        $this->insertThreadPost(2, self::ROOT, 2, null);
        $this->insertThreadPost(3, self::ROOT, 3, self::THIRD_REPLY);
        $this->insertCard(1, self::ROOT, 0, 1, 2);
        $this->insertCard(2, self::ROOT, 1, 2, 3);

        $this->migrateUp();

        self::assertSame(
            [self::ROOT => null, $this->findEntryId(self::FIRST_REPLY) => self::ROOT],
            $this->connection->fetchAllKeyValue('SELECT id, parent_id FROM entry ORDER BY id'),
        );
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM link_card'));
    }

    public function testTwoRootsSharingAReplyShareOneEntry(): void
    {
        $this->insertEntry(11, self::FEED, 'https://mastodon.example/@lars/99');
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);
        $this->insertThreadPost(2, 11, 1, self::FIRST_REPLY);
        $this->insertThreadPost(3, 11, 2, self::SECOND_REPLY);
        $this->insertCard(1, self::ROOT, 0, 1, 1);
        $this->insertCard(2, 11, 0, 2, 2);

        $this->migrateUp();

        $shared = $this->findEntryId(self::FIRST_REPLY);
        self::assertSame(self::ROOT, $this->findParentId($shared));
        self::assertSame($shared, $this->findParentId($this->findEntryId(self::SECOND_REPLY)));
        self::assertSame(
            [[$shared, 0, 1]],
            $this->connection->fetchAllNumeric('SELECT entry_id, position, shared_link_id FROM link_card'),
        );
    }

    public function testAReplyParentLoopLinksOneWayOnly(): void
    {
        $this->insertEntry(20, self::FEED, self::FIRST_REPLY, replyParent: self::SECOND_REPLY);
        $this->insertEntry(21, self::FEED, self::SECOND_REPLY, replyParent: self::FIRST_REPLY);
        $this->insertEntry(22, self::FEED, self::THIRD_REPLY, replyParent: self::THIRD_REPLY);

        $this->migrateUp();

        self::assertSame(
            [self::ROOT => null, 20 => 21, 21 => null, 22 => null],
            $this->connection->fetchAllKeyValue('SELECT id, parent_id FROM entry ORDER BY id'),
        );
    }

    public function testAThreadPostNamingItsOwnRootLinksNothing(): void
    {
        $this->insertThreadPost(1, self::ROOT, 1, self::ROOT_URL);
        $this->insertThreadPost(2, self::ROOT, 2, self::SECOND_REPLY);

        $this->migrateUp();

        self::assertSame(
            [self::ROOT => null],
            $this->connection->fetchAllKeyValue('SELECT id, parent_id FROM entry ORDER BY id'),
        );
    }

    public function testAStoredEntryAnsweringAThreadPostHangsUnderItsContinuation(): void
    {
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);
        $this->insertEntry(20, self::FEED, self::SECOND_REPLY, replyParent: self::FIRST_REPLY);

        $this->migrateUp();

        $continuation = $this->findEntryId(self::FIRST_REPLY);
        self::assertSame(self::ROOT, $this->findParentId($continuation));
        self::assertSame($continuation, $this->findParentId(20));
    }

    public function testAStoredEntryByAnotherAuthorIsLeftAloneAndNotCopied(): void
    {
        $this->insertEntry(20, self::FEED, self::FIRST_REPLY, 'Someone else');
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);
        $this->insertThreadPost(2, self::ROOT, 2, self::SECOND_REPLY);

        $this->migrateUp();

        self::assertSame(
            [self::ROOT => null, 20 => null],
            $this->connection->fetchAllKeyValue('SELECT id, parent_id FROM entry ORDER BY id'),
        );
    }

    public function testARootCountsAtLeastItsChain(): void
    {
        $this->connection->executeStatement('INSERT INTO canonical_item (id, self_reply_count) VALUES (7, 1), (8, 9)');
        $this->insertEntry(11, self::FEED, 'https://mastodon.example/@lars/200');
        $this->insertEntry(12, self::FEED, 'https://mastodon.example/@lars/300');
        $this->connection->executeStatement('UPDATE entry SET canonical_item_id = 7 WHERE id = 11');
        $this->connection->executeStatement('UPDATE entry SET canonical_item_id = 8 WHERE id = 12');
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);
        $this->insertThreadPost(2, self::ROOT, 2, self::SECOND_REPLY);
        foreach ([3, 4, 5] as $position) {
            $this->insertThreadPost($position, 11, $position, 'https://mastodon.example/@lars/200/' . $position);
        }
        $this->insertThreadPost(6, 12, 1, 'https://mastodon.example/@lars/300/1');

        $this->migrateUp();

        self::assertSame(
            [self::ROOT => 2, 11 => 0, 12 => 0],
            $this->connection->fetchAllKeyValue('SELECT id, self_reply_count FROM entry WHERE parent_id IS NULL ORDER BY id'),
        );
        self::assertSame(
            [7 => 3, 8 => 9],
            $this->connection->fetchAllKeyValue('SELECT id, self_reply_count FROM canonical_item ORDER BY id'),
        );
    }

    public function testAnOutletsContinuationKeysItsArticle(): void
    {
        $blogPost = 'https://blog.example/posts/1';
        $this->insertEntry(11, 3, 'https://blog.example/posts/0');
        $this->insertThreadPost(1, 11, 1, $blogPost);

        $this->migrateUp();

        $urlHash = EntryUrlHashes::production()->hashEntryUrlInFeed($blogPost, $blogPost, 'https://blog.example/');
        self::assertNotNull($urlHash);
        self::assertSame(
            [$urlHash, $urlHash],
            $this->connection->fetchNumeric('SELECT url_hash, article_hash FROM entry WHERE guid = ?', [$blogPost]),
        );
    }

    public function testCardsStillMoveOntoAContinuationAnEarlierRunInserted(): void
    {
        $this->insertEntry(20, self::FEED, self::FIRST_REPLY);
        $this->connection->executeStatement('UPDATE entry SET parent_id = ? WHERE id = 20', [self::ROOT]);
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);
        $this->insertCard(1, self::ROOT, 0, 1, null);
        $this->insertCard(2, self::ROOT, 1, 2, 1);

        $this->migrateUp();

        self::assertSame(
            [[self::ROOT, 0, 1], [20, 0, 2]],
            $this->connection->fetchAllNumeric('SELECT entry_id, position, shared_link_id FROM link_card ORDER BY id'),
        );
    }

    public function testARunThatStoppedBeforeItsDropsFinishesTheSameOnRerun(): void
    {
        $this->seedThreadWithCards();
        $this->runDataPassOnly();
        $afterDataPass = $this->readState();

        $this->migrateUp();

        self::assertSame($afterDataPass, $this->readState());
        self::assertFalse($this->connection->createSchemaManager()->tablesExist(['thread_post']));
    }

    public function testARunThatStoppedAtTheLastDropFinishesOnRerun(): void
    {
        $this->seedThreadWithCards();
        $migration = new Version20261204130000($this->connection, new NullLogger());
        $migration->up($this->connection->createSchemaManager()->introspectSchema());
        $queries = $migration->getSql();
        array_pop($queries);
        foreach ($queries as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
        $beforeRerun = $this->readState();
        self::assertArrayNotHasKey('reply_parent', $this->connection->createSchemaManager()->listTableColumns('entry'));
        self::assertTrue($this->connection->createSchemaManager()->tablesExist(['thread_post']));

        $this->migrateUp();

        self::assertSame($beforeRerun, $this->readState());
        self::assertFalse($this->connection->createSchemaManager()->tablesExist(['thread_post']));
    }

    public function testARunOverAMigratedSchemaIsSkipped(): void
    {
        $this->migrateUp();

        $this->expectException(SkipMigration::class);
        $this->migrateUp();
    }

    public function testTheLinkCardTableLosesItsThreadPostColumn(): void
    {
        $this->migrateUp();

        $columns = array_keys($this->connection->createSchemaManager()->listTableColumns('link_card'));
        self::assertSame(['id', 'position', 'entry_id', 'shared_link_id'], $columns);
        self::assertSame(
            ['idx_a7530a7a8c730ec6', 'idx_a7530a7aba364942', 'uniq_link_card_entry_position'],
            $this->listLinkCardIndexes(),
        );
    }

    public function testDownIsRefused(): void
    {
        $this->migrateUp();

        $this->expectException(IrreversibleMigration::class);
        new Version20261204130000($this->connection, new NullLogger())
            ->down($this->connection->createSchemaManager()->introspectSchema());
    }

    public function testItLinksAndCreatesInBatches(): void
    {
        $few = $this->countStatementsMigrating(2);
        $this->setUp();
        $many = $this->countStatementsMigrating(50);

        self::assertSame($few, $many);
        self::assertSame(250, $this->countRows('SELECT COUNT(*) FROM entry WHERE parent_id IS NOT NULL'));
    }

    private function countStatementsMigrating(int $roots): int
    {
        for ($root = 1; $root <= $roots; ++$root) {
            $rootId = 1000 + $root;
            $this->insertEntry($rootId, self::FEED, 'https://mastodon.example/@lars/' . $rootId);
            $this->insertEntry(5000 + $root, self::FEED, 'https://mastodon.example/@lars/r' . $root, replyParent: self::ROOT_URL);
            for ($position = 1; $position <= 4; ++$position) {
                $post = $root * 10 + $position;
                $this->insertThreadPost($post, $rootId, $position, 'https://mastodon.example/@lars/' . $rootId . '/' . $position);
                $this->insertCard($post, $rootId, $position, 1, $post);
            }
        }
        $this->statementLog->records = [];
        $this->migrateUp();

        return \count(array_filter(
            $this->statementLog->records,
            static fn (array $record): bool => str_starts_with($record['message'], 'Executing'),
        ));
    }

    private function insertEntry(int $id, int $feed, string $url, string $author = 'Lars', ?string $replyParent = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO entry (id, feed_id, guid, guid_hash, url, url_hash, title, author, author_url, author_avatar_url,'
            . ' created_at, effective_date, reply_parent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id, $feed, $url, EntryGuid::hashGuid($url), $url,
                EntryUrlHashes::production()->hashEntryUrl($url, $url), 'Post ' . $id, $author,
                'https://mastodon.example/@' . strtolower(str_replace(' ', '', $author)), 'https://mastodon.example/lars.png',
                '2026-12-01 09:00:00', '2026-12-01 09:30:00', $replyParent,
            ],
        );
    }

    private function insertThreadPost(int $id, int $root, int $position, ?string $url, ?string $publishedAt = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO thread_post (id, entry_id, position, url, published_at, content_html, media) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$id, $root, $position, $url, $publishedAt, '<p>reply ' . $id . '</p>', '[{"url":"https://media.example/' . $id . '.jpg"}]'],
        );
    }

    private function insertCard(int $id, int $entry, int $position, int $link, ?int $threadPost): void
    {
        $this->connection->executeStatement(
            'INSERT INTO link_card (id, position, entry_id, thread_post_id, shared_link_id) VALUES (?, ?, ?, ?, ?)',
            [$id, $position, $entry, $threadPost, $link],
        );
    }

    private function findEntryId(string $guid): int
    {
        $id = $this->connection->fetchOne('SELECT id FROM entry WHERE guid = ?', [$guid]);
        self::assertIsInt($id);

        return $id;
    }

    private function findParentId(int $entry): ?int
    {
        $parent = $this->connection->fetchOne('SELECT parent_id FROM entry WHERE id = ?', [$entry]);
        self::assertTrue($parent === null || \is_int($parent));

        return $parent;
    }

    private function countRows(string $sql): int
    {
        $count = $this->connection->fetchOne($sql);
        self::assertIsInt($count);

        return $count;
    }

    /** @return list<string> */
    private function listLinkCardIndexes(): array
    {
        $names = array_keys($this->connection->createSchemaManager()->listTableIndexes('link_card'));
        $names = array_values(array_filter($names, static fn (string $name): bool => $name !== 'primary'));
        sort($names);

        return $names;
    }

    private function seedThreadWithCards(): void
    {
        $this->insertThreadPost(1, self::ROOT, 1, self::FIRST_REPLY);
        $this->insertThreadPost(2, self::ROOT, 2, self::SECOND_REPLY);
        $this->insertEntry(20, self::FEED, self::THIRD_REPLY, replyParent: self::SECOND_REPLY);
        $this->insertCard(1, self::ROOT, 0, 1, null);
        $this->insertCard(2, self::ROOT, 1, 2, 1);
        $this->insertCard(3, self::ROOT, 2, 3, 2);
    }

    private function runDataPassOnly(): void
    {
        new Version20261204130000($this->connection, new NullLogger())
            ->up($this->connection->createSchemaManager()->introspectSchema());
    }

    /** @return list<list<list<mixed>>> */
    private function readState(): array
    {
        return [
            $this->connection->fetchAllNumeric('SELECT id, guid, parent_id, self_reply_count FROM entry ORDER BY id'),
            $this->connection->fetchAllNumeric('SELECT id, entry_id, position, shared_link_id FROM link_card ORDER BY id'),
        ];
    }

    private function migrateUp(): void
    {
        $migration = new Version20261204130000($this->connection, new NullLogger());
        $migration->up($this->connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    /** @return list<string> the tables the migration reads and rewrites, as the migration before it leaves them */
    private static function buildPreMigrationSchema(): array
    {
        return [
            'CREATE TABLE feed (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, site_url VARCHAR(2048) DEFAULT NULL,'
            . ' network VARCHAR(16) DEFAULT NULL)',
            'CREATE TABLE shared_link (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL)',
            'CREATE TABLE canonical_item (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
            . ' self_reply_count SMALLINT DEFAULT 0 NOT NULL)',
            'CREATE TABLE entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, guid CLOB NOT NULL, guid_hash VARCHAR(64) NOT NULL,'
            . ' url VARCHAR(2048) DEFAULT NULL, title VARCHAR(1024) NOT NULL, author VARCHAR(255) DEFAULT NULL,'
            . ' summary CLOB DEFAULT NULL, content_html CLOB DEFAULT NULL, published_at DATETIME DEFAULT NULL,'
            . ' created_at DATETIME NOT NULL, feed_id INTEGER NOT NULL,'
            . " effective_date DATETIME DEFAULT '1970-01-01 00:00:00' NOT NULL, url_hash VARCHAR(64) DEFAULT NULL,"
            . ' media CLOB DEFAULT NULL, title_derived BOOLEAN DEFAULT 0 NOT NULL, author_url VARCHAR(2048) DEFAULT NULL,'
            . ' author_avatar_url VARCHAR(2048) DEFAULT NULL, self_reply_count SMALLINT DEFAULT 0 NOT NULL,'
            . ' reply_parent CLOB DEFAULT NULL, article_hash VARCHAR(64) DEFAULT NULL,'
            . ' canonical_item_id INTEGER DEFAULT NULL REFERENCES canonical_item (id) ON DELETE SET NULL,'
            . ' parent_id INTEGER DEFAULT NULL CONSTRAINT fk_entry_parent REFERENCES entry (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_2B219D7051A5BC03 FOREIGN KEY (feed_id) REFERENCES feed (id) ON DELETE CASCADE'
            . ' NOT DEFERRABLE INITIALLY IMMEDIATE)',
            'CREATE UNIQUE INDEX uniq_entry_feed_guid ON entry (feed_id, guid_hash)',
            'CREATE INDEX idx_entry_url_hash ON entry (url_hash, id)',
            'CREATE INDEX idx_entry_parent ON entry (parent_id)',
            'CREATE TABLE thread_post (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, entry_id INTEGER NOT NULL,'
            . ' position SMALLINT NOT NULL, url VARCHAR(2048) DEFAULT NULL, published_at DATETIME DEFAULT NULL,'
            . ' content_html CLOB NOT NULL, media CLOB DEFAULT NULL,'
            . ' CONSTRAINT FK_DE3B7003BA364942 FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE)',
            'CREATE INDEX IDX_DE3B7003BA364942 ON thread_post (entry_id)',
            'CREATE UNIQUE INDEX uniq_thread_post_entry_position ON thread_post (entry_id, position)',
            'CREATE TABLE "link_card" (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, position SMALLINT NOT NULL,'
            . ' entry_id INTEGER NOT NULL, thread_post_id INTEGER DEFAULT NULL, shared_link_id INTEGER NOT NULL,'
            . ' CONSTRAINT FK_A7530A7AFA33EB65 FOREIGN KEY (thread_post_id) REFERENCES thread_post (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_A7530A7ABA364942 FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_A7530A7A8C730EC6 FOREIGN KEY (shared_link_id) REFERENCES shared_link (id))',
            'CREATE UNIQUE INDEX uniq_link_card_entry_position ON link_card (entry_id, position)',
            'CREATE INDEX IDX_A7530A7ABA364942 ON link_card (entry_id)',
            'CREATE INDEX IDX_A7530A7AFA33EB65 ON link_card (thread_post_id)',
            'CREATE INDEX IDX_A7530A7A8C730EC6 ON link_card (shared_link_id)',
        ];
    }
}
