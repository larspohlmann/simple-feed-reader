<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261225160000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261225160000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261225160000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE planned_task_run (task VARCHAR(48) NOT NULL, driver VARCHAR(16) NOT NULL,'
            . ' PRIMARY KEY (task))',
        );
        $this->insertRun('muted_terms', 'tick');
        $this->insertRun('refresh', 'scheduler');
    }

    public function testUpRenamesTheRunAndDownRenamesItBack(): void
    {
        $this->migrate('up');
        self::assertSame(['refresh' => 'scheduler', 'rules' => 'tick'], $this->findDrivers());

        $this->migrate('down');
        self::assertSame(['muted_terms' => 'tick', 'refresh' => 'scheduler'], $this->findDrivers());
    }

    public function testUpLeavesARunAlreadyRecordedUnderTheNewName(): void
    {
        $this->insertRun('rules', 'scheduler');

        $this->expectException(SkipMigration::class);

        $this->migrate('up');
    }

    public function testDownDropsTheRunTheOldReleaseCannotRead(): void
    {
        $this->insertRun('rules', 'scheduler');

        $this->migrate('down');

        self::assertSame(['muted_terms' => 'tick', 'refresh' => 'scheduler'], $this->findDrivers());
    }

    /** @param 'up'|'down' $direction */
    private function migrate(string $direction): void
    {
        $migration = new Version20261225160000($this->connection, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            /** @var list<string> $parameters */
            $parameters = $query->getParameters();
            $this->connection->executeStatement($query->getStatement(), $parameters);
        }
    }

    private function insertRun(string $task, string $driver): void
    {
        $this->connection->insert('planned_task_run', ['task' => $task, 'driver' => $driver]);
    }

    /** @return array<mixed> */
    private function findDrivers(): array
    {
        return $this->connection->fetchAllKeyValue('SELECT task, driver FROM planned_task_run ORDER BY task');
    }
}
