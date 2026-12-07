<?php

declare(strict_types=1);

namespace App\Tests\Doctrine\ContentWrite;

use App\Doctrine\ContentWrite\ContentWriteMiddleware;
use App\Doctrine\ContentWrite\ContentWriteObserverInterface;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class ContentWriteConnectionTest extends TestCase implements ContentWriteObserverInterface
{
    /** @var list<list<string>> */
    private array $reports = [];

    private Connection $connection;

    protected function setUp(): void
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([new ContentWriteMiddleware($this)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->connection->executeStatement('CREATE TABLE entry (id INTEGER PRIMARY KEY, title TEXT)');
        $this->connection->executeStatement('CREATE TABLE tag (id INTEGER PRIMARY KEY, name TEXT)');
        $this->reports = [];
    }

    public function recordWrites(array $tables): void
    {
        $this->reports[] = $tables;
    }

    public function testAutocommitWriteReportsAtOnce(): void
    {
        $this->connection->executeStatement('INSERT INTO entry (title) VALUES (?)', ['prepared']);
        self::assertSame([['entry']], $this->reports);

        $this->connection->executeStatement("INSERT INTO tag (name) VALUES ('executed')");
        self::assertSame([['entry'], ['tag']], $this->reports);
    }

    public function testTransactionReportsOnlyAtCommit(): void
    {
        $this->connection->beginTransaction();
        $this->connection->executeStatement('INSERT INTO entry (title) VALUES (?)', ['first']);
        $this->connection->executeStatement("UPDATE entry SET title = 'second'");
        $this->connection->beginTransaction();
        $this->connection->executeStatement('INSERT INTO tag (name) VALUES (?)', ['nested']);
        $this->connection->commit();
        self::assertSame([], $this->reports);

        $this->connection->commit();

        [$tables] = $this->collectReports();
        sort($tables);
        self::assertSame(['entry', 'tag'], $tables);
        self::assertCount(1, $this->collectReports());
    }

    public function testRollbackReportsNothing(): void
    {
        $this->connection->beginTransaction();
        $this->connection->executeStatement('INSERT INTO entry (title) VALUES (?)', ['dropped']);
        $this->connection->rollBack();

        self::assertSame([], $this->reports);
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM entry'));

        $this->connection->beginTransaction();
        $this->connection->commit();
        self::assertSame([], $this->reports);
    }

    public function testReadsReportNothing(): void
    {
        $this->connection->fetchAllAssociative('SELECT id FROM entry WHERE id = ?', [1]);
        $this->connection->fetchOne('SELECT COUNT(*) FROM tag');
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');

        self::assertSame([], $this->reports);
    }

    public function testAWriteThatChangesNoRowReportsNothing(): void
    {
        $this->connection->executeStatement('UPDATE entry SET title = ? WHERE id = ?', ['none', 404]);
        $this->connection->executeStatement('DELETE FROM tag WHERE id = 404');

        self::assertSame([], $this->reports);
    }

    /** @return list<list<string>> */
    private function collectReports(): array
    {
        return $this->reports;
    }
}
