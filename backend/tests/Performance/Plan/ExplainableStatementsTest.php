<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExplainableStatementsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function provideExplainedStatements(): iterable
    {
        yield 'select' => ['SELECT e0_.id FROM entry e0_ WHERE e0_.feed_id = ?'];
        yield 'parenthesised union' => ['(SELECT 1) UNION (SELECT 2)'];
        yield 'common table expression' => ['WITH newest AS (SELECT 1 AS id) SELECT id FROM newest'];
        yield 'update' => ['UPDATE entry_state SET is_read = 1 WHERE user_id = ?'];
        yield 'delete' => ["DELETE FROM entry\nWHERE id IN (?)"];
        yield 'insert from a select' => ['INSERT INTO entry_state (entry_id, user_id) SELECT id, ? FROM entry'];
    }

    #[DataProvider('provideExplainedStatements')]
    public function testItExplainsReadsAndSetWrites(string $sql): void
    {
        self::assertTrue(ExplainableStatements::isExplained($sql));
    }

    /** @return iterable<string, array{string}> */
    public static function provideDroppedStatements(): iterable
    {
        yield 'savepoint' => ['SAVEPOINT DOCTRINE_2'];
        yield 'release' => ['RELEASE SAVEPOINT DOCTRINE_2'];
        yield 'set' => ['SET NAMES utf8mb4'];
        yield 'start transaction' => ['START TRANSACTION'];
        yield 'quoted start transaction' => ['"START TRANSACTION"'];
        yield 'quoted commit' => ['"COMMIT"'];
        yield 'begin' => ['BEGIN'];
        yield 'commit' => ['COMMIT'];
        yield 'rollback to a savepoint' => ['ROLLBACK TO SAVEPOINT DOCTRINE_2'];
        yield 'insert values' => ['INSERT INTO tag (name, user_id) VALUES (?, ?)'];
        yield 'insert values with a select inside' => ['INSERT INTO tag (user_id) VALUES ((SELECT 1))'];
        yield 'replace values' => ['REPLACE INTO perf_seed_marker (generator_version) VALUES (?)'];
    }

    #[DataProvider('provideDroppedStatements')]
    public function testItDropsTransactionControlAndRowInserts(string $sql): void
    {
        self::assertFalse(ExplainableStatements::isExplained($sql));
    }

    /** @return iterable<string, array{string}> */
    public static function provideUnknownStatements(): iterable
    {
        yield 'show' => ['SHOW TABLES'];
        yield 'call' => ['CALL refresh_counts()'];
        yield 'insert set' => ['INSERT INTO tag SET name = ?'];
        yield 'replace from a select' => ['REPLACE INTO tag (name) SELECT name FROM tag'];
    }

    #[DataProvider('provideUnknownStatements')]
    public function testAnUnknownKindFailsLoudly(string $sql): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($sql);

        ExplainableStatements::isExplained($sql);
    }
}
