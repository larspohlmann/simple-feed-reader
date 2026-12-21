<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\EntryStateMarkIndexes;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220120000 extends AbstractMigration
{
    private const array FLAGS = ['is_favorite', 'is_kept'];
    private const array DATES = ['favorited_at', 'kept_at'];
    private const array INDEXES = EntryStateMarkIndexes::COLUMNS;

    public function getDescription(): string
    {
        return 'Store when an entry was favourited or kept instead of a flag (#3129).';
    }

    public function up(Schema $schema): void
    {
        $existing = $this->listColumnAndIndexNames();
        $this->skipIf(
            [] === array_intersect(self::FLAGS, $existing) && [] === $this->absent(array_keys(self::INDEXES), $existing),
            'Already applied.',
        );

        $this->addDateColumns($this->absent(self::DATES, $existing));
        if ($this->hasAll(self::FLAGS, $existing)) {
            $this->addSql($this->isMySql() ? $this->fillDatesJoinSql() : $this->fillDatesSubquerySql());
        }
        $this->dropFlags(array_values(array_intersect(self::FLAGS, $existing)));
        $this->addIndexes($this->absent(array_keys(self::INDEXES), $existing));
    }

    public function down(Schema $schema): void
    {
        $existing = $this->listColumnAndIndexNames();
        $this->skipIf([] === array_intersect(self::DATES, $existing), 'Not applied.');

        $this->addFlagColumns($this->absent(self::FLAGS, $existing));
        if ($this->hasAll(self::DATES, $existing)) {
            $this->addSql(
                'UPDATE entry_state SET is_favorite = favorited_at IS NOT NULL, is_kept = kept_at IS NOT NULL'
                . ' WHERE favorited_at IS NOT NULL OR kept_at IS NOT NULL',
            );
        }
        $this->dropIndexesAndDates(
            array_values(array_intersect(array_keys(self::INDEXES), $existing)),
            array_values(array_intersect(self::DATES, $existing)),
        );
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** @param list<string> $missing */
    private function addDateColumns(array $missing): void
    {
        if ($this->isMySql()) {
            $this->addSqlWhenNotEmpty('ALTER TABLE entry_state ', array_map(
                static fn (string $column): string => \sprintf('ADD %s DATETIME DEFAULT NULL', $column),
                $missing,
            ));

            return;
        }
        foreach ($missing as $column) {
            $this->addSql(\sprintf('ALTER TABLE entry_state ADD COLUMN %s DATETIME DEFAULT NULL', $column));
        }
    }

    /** @param list<string> $existingFlags */
    private function dropFlags(array $existingFlags): void
    {
        if ($this->isMySql()) {
            $this->addSqlWhenNotEmpty('ALTER TABLE entry_state ', array_map(
                static fn (string $flag): string => 'DROP ' . $flag,
                $existingFlags,
            ));

            return;
        }
        foreach ($existingFlags as $flag) {
            $this->addSql('ALTER TABLE entry_state DROP COLUMN ' . $flag);
        }
    }

    /** @param list<string> $missing */
    private function addIndexes(array $missing): void
    {
        if ($this->isMySql()) {
            $this->addSqlWhenNotEmpty('ALTER TABLE entry_state ', array_map(
                static fn (string $index): string => \sprintf('ADD INDEX %s (user_id, %s)', $index, self::INDEXES[$index]),
                $missing,
            ));

            return;
        }
        if ([] !== $missing) {
            foreach (EntryStateMarkIndexes::installPartial() as $statement) {
                $this->addSql($statement);
            }
        }
    }

    /** @param list<string> $missing */
    private function addFlagColumns(array $missing): void
    {
        if ($this->isMySql()) {
            $this->addSqlWhenNotEmpty('ALTER TABLE entry_state ', array_map(
                static fn (string $flag): string => \sprintf('ADD %s TINYINT DEFAULT 0 NOT NULL', $flag),
                $missing,
            ));

            return;
        }
        foreach ($missing as $flag) {
            $this->addSql(\sprintf('ALTER TABLE entry_state ADD COLUMN %s BOOLEAN DEFAULT 0 NOT NULL', $flag));
        }
    }

    /**
     * @param list<string> $indexes
     * @param list<string> $dates
     */
    private function dropIndexesAndDates(array $indexes, array $dates): void
    {
        if ($this->isMySql()) {
            $this->addSqlWhenNotEmpty('ALTER TABLE entry_state ', [
                ...array_map(static fn (string $index): string => 'DROP INDEX ' . $index, $indexes),
                ...array_map(static fn (string $date): string => 'DROP ' . $date, $dates),
                ...array_map(static fn (string $flag): string => 'ALTER ' . $flag . ' DROP DEFAULT', self::FLAGS),
            ]);

            return;
        }
        foreach ($indexes as $index) {
            $this->addSql('DROP INDEX ' . $index);
        }
        foreach ($dates as $date) {
            $this->addSql('ALTER TABLE entry_state DROP COLUMN ' . $date);
        }
    }

    /** @param list<string> $clauses */
    private function addSqlWhenNotEmpty(string $prefix, array $clauses): void
    {
        if ([] !== $clauses) {
            $this->addSql($prefix . implode(', ', $clauses));
        }
    }

    private function fillDatesJoinSql(): string
    {
        return 'UPDATE entry_state es JOIN entry e ON e.id = es.entry_id'
            . ' SET es.favorited_at = CASE WHEN es.is_favorite = 1 THEN e.effective_date END,'
            . ' es.kept_at = CASE WHEN es.is_kept = 1 THEN e.effective_date END'
            . ' WHERE es.is_favorite = 1 OR es.is_kept = 1';
    }

    private function fillDatesSubquerySql(): string
    {
        $effectiveDate = '(SELECT e.effective_date FROM entry e WHERE e.id = entry_state.entry_id)';

        return 'UPDATE entry_state SET'
            . ' favorited_at = CASE WHEN is_favorite = 1 THEN ' . $effectiveDate . ' END,'
            . ' kept_at = CASE WHEN is_kept = 1 THEN ' . $effectiveDate . ' END'
            . ' WHERE is_favorite = 1 OR is_kept = 1';
    }

    /**
     * @param list<string> $names
     * @param list<string> $existing
     *
     * @return list<string>
     */
    private function absent(array $names, array $existing): array
    {
        return array_values(array_diff($names, $existing));
    }

    /**
     * @param list<string> $names
     * @param list<string> $existing
     */
    private function hasAll(array $names, array $existing): bool
    {
        return [] === $this->absent($names, $existing);
    }

    /**
     * Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables.
     *
     * @return list<string>
     */
    private function listColumnAndIndexNames(): array
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
        $table = $this->connection->createSchemaManager()->introspectTable('entry_state');

        return [
            ...array_map(static fn (Column $column): string => $column->getName(), $table->getColumns()),
            ...array_values(array_map(static fn (Index $index): string => $index->getName(), $table->getIndexes())),
        ];
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
