<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261030170000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261030170000Test extends TestCase
{
    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261030170000.php';
    }

    public function testMySqlRecordsTheVersionWithNothingToRun(): void
    {
        $migration = $this->buildMySqlMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    public function testMySqlRevertsWithNothingToRun(): void
    {
        $migration = $this->buildMySqlMigration();
        $migration->down(new Schema());

        self::assertSame([], $migration->getSql());
    }

    private function buildMySqlMigration(): Version20261030170000
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.0.36']);

        return new Version20261030170000($connection, new NullLogger());
    }
}
