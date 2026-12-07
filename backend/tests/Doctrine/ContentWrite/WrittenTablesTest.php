<?php

declare(strict_types=1);

namespace App\Tests\Doctrine\ContentWrite;

use App\Doctrine\ContentWrite\WrittenTables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WrittenTablesTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function statements(): iterable
    {
        yield 'an insert' => ['INSERT INTO entry (feed_id, guid) VALUES (?, ?)', ['entry']];
        yield 'an insert on SQLite that ignores duplicates' => [
            'INSERT OR IGNORE INTO entry_state (user_id, entry_id) VALUES (?, ?)',
            ['entry_state'],
        ];
        yield 'an insert on MySQL that ignores duplicates' => [
            'INSERT IGNORE INTO entry_state (user_id, entry_id) VALUES (?, ?)',
            ['entry_state'],
        ];
        yield 'an insert that replaces on SQLite' => [
            'INSERT OR REPLACE INTO entry_search(rowid, title) VALUES (?, ?)',
            ['entry_search'],
        ];
        yield 'an upsert on MySQL' => [
            'INSERT INTO shared_link (url) VALUES (?) ON DUPLICATE KEY UPDATE url = VALUES(url)',
            ['shared_link'],
        ];
        yield 'an upsert on SQLite' => [
            'INSERT INTO shared_link (url) VALUES (?) ON CONFLICT (url_hash) DO UPDATE SET url = excluded.url',
            ['shared_link'],
        ];
        yield 'an insert from a select' => [
            'INSERT INTO entry (feed_id, guid) SELECT :savedFeedId, guid FROM entry WHERE id = :id',
            ['entry'],
        ];
        yield 'a replace' => ['REPLACE INTO worker_heartbeat (name, touched_at) VALUES (?, ?)', ['worker_heartbeat']];
        yield 'an update DQL generates' => [
            'UPDATE entry_state SET is_hidden = ?, hidden_at = ? WHERE id IN (?)',
            ['entry_state'],
        ];
        yield 'an update with a subquery' => [
            'UPDATE entry SET article_hash = (SELECT h FROM shared_link WHERE id = 1)',
            ['entry'],
        ];
        yield 'a delete' => ['DELETE FROM link_card WHERE entry_id = ?', ['link_card']];
        yield 'a MySQL-quoted table' => ['UPDATE `entry` SET title = ?', ['entry']];
        yield 'a SQLite-quoted table' => ['DELETE FROM "entry_category" WHERE entry_id = ?', ['entry_category']];
        yield 'an upper-case table' => ['INSERT INTO Entry (id) VALUES (1)', ['entry']];
        yield 'lower-case keywords after whitespace' => ["\n  \tinsert into tag (name) values (?)", ['tag']];
        yield 'after a line comment' => ["-- seed\nDELETE FROM tag", ['tag']];
        yield 'after a block comment' => ['/* sweep */ UPDATE feed SET title = ?', ['feed']];
        yield 'a select' => ['SELECT id FROM entry WHERE id IN (SELECT entry_id FROM link_card)', []];
        yield 'a select that names a write keyword' => ["SELECT 'DELETE FROM entry'", []];
        yield 'a savepoint' => ['SAVEPOINT DOCTRINE_2', []];
        yield 'a savepoint release' => ['RELEASE SAVEPOINT DOCTRINE_2', []];
        yield 'a rollback to a savepoint' => ['ROLLBACK TO SAVEPOINT DOCTRINE_2', []];
        yield 'a pragma' => ['PRAGMA foreign_keys = ON', []];
        yield 'only a comment' => ['-- nothing', []];
        yield 'an empty statement' => ['', []];
        yield 'a keyword that only starts a word' => ['UPDATED_AT', []];
    }

    /** @param list<string> $expectedTables */
    #[DataProvider('statements')]
    public function testFindsTheTableAStatementWrites(string $sql, array $expectedTables): void
    {
        self::assertSame($expectedTables, WrittenTables::fromSql($sql));
    }
}
