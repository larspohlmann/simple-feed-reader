<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\EntryLabelRuleIndex;
use App\Repository\PlannerStatisticsRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class EntryLabelRuleIndexTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE entry_label (label_id INTEGER NOT NULL, entry_id INTEGER NOT NULL,'
            . ' rule_id INTEGER DEFAULT NULL, PRIMARY KEY (label_id, entry_id))',
        );
        $this->connection->executeStatement('CREATE INDEX idx_entry_label_rule ON entry_label (rule_id)');
        $this->connection->executeStatement(
            'WITH RECURSIVE counter(value) AS'
            . ' (SELECT 1 UNION ALL SELECT value + 1 FROM counter WHERE value < 4000)'
            . ' INSERT INTO entry_label (label_id, entry_id, rule_id)'
            . ' SELECT value % 5, value, CASE WHEN value % 4 = 0 THEN value END FROM counter',
        );
    }

    public function testInstallPartialLeavesOnlyRuleLabelsInTheIndex(): void
    {
        $this->installPartial();

        self::assertSame(
            'CREATE INDEX idx_entry_label_rule ON entry_label (rule_id) WHERE rule_id IS NOT NULL',
            $this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'idx_entry_label_rule'"),
        );
    }

    public function testHandLabelsArePlannedWithoutTheIndex(): void
    {
        $this->installPartial();

        self::assertStringNotContainsString(
            EntryLabelRuleIndex::NAME,
            $this->explain('SELECT entry_id FROM entry_label WHERE label_id = 3 AND rule_id IS NULL'),
        );
    }

    public function testTheLabelsOfARuleStillUseTheIndex(): void
    {
        $this->installPartial();

        self::assertStringContainsString(
            EntryLabelRuleIndex::NAME,
            $this->explain('SELECT entry_id FROM entry_label WHERE rule_id = 40'),
        );
    }

    /** Analyzed as the app samples: with the plain index, these statistics rate it selective for hand labels. */
    private function installPartial(): void
    {
        foreach (EntryLabelRuleIndex::installPartial() as $statement) {
            $this->connection->executeStatement($statement);
        }
        new PlannerStatisticsRepository($this->connection)->refresh();
    }

    private function explain(string $query): string
    {
        $steps = $this->connection->fetchAllAssociative('EXPLAIN QUERY PLAN ' . $query);

        return implode("\n", array_filter(array_column($steps, 'detail'), is_string(...)));
    }
}
