<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A run already recorded under the new name stays, and the old row is left: nothing reads it any more. On the way back
 * the new row goes, as the old release fails on a task it does not know.
 */
final class Version20261225160000 extends AbstractMigration
{
    private const string OLD_TASK = 'muted_terms';

    private const string NEW_TASK = 'rules';

    public function getDescription(): string
    {
        return 'Rename the planned task that matches rules, keeping its last run (#3219).';
    }

    public function up(Schema $schema): void
    {
        $this->rename(self::OLD_TASK, self::NEW_TASK);
    }

    public function down(Schema $schema): void
    {
        if ($this->hasRun(self::OLD_TASK)) {
            $this->addSql('DELETE FROM planned_task_run WHERE task = ?', [self::NEW_TASK]);

            return;
        }
        $this->rename(self::NEW_TASK, self::OLD_TASK);
    }

    private function rename(string $from, string $to): void
    {
        $this->skipIf($this->hasRun($to), 'The task has a run under that name already.');

        $this->addSql('UPDATE planned_task_run SET task = ? WHERE task = ?', [$to, $from]);
    }

    private function hasRun(string $task): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM planned_task_run WHERE task = ?', [$task]);
    }
}
