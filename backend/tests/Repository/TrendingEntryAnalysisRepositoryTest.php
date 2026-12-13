<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Repository\TrendingEntryAnalysisRepository;
use App\Repository\TrendingEntryRepository;
use App\Service\Curation\Trending\Model\StoredEntryAnalysisModel;
use App\Service\Curation\Trending\Model\WindowRowModel;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;

final class TrendingEntryAnalysisRepositoryTest extends DbTestCase
{
    public function testASavedAnalysisIsReadBackWithTheWindowEntry(): void
    {
        $entry = $this->buildEntry();
        $stored = new StoredEntryAnalysisModel(
            str_repeat('a', 32),
            '{"texts":[[],[],[],[]],"articleLanguage":null}',
            self::at('2031-05-14 12:00:00'),
        );

        $this->analyses()->saveAll([$entry->requireId() => $stored]);

        self::assertEquals($stored, $this->readOnlyWindowRow()->storedAnalysis);
    }

    public function testSavingAgainOverwritesTheRow(): void
    {
        $entryId = $this->buildEntry()->requireId();
        $second = new StoredEntryAnalysisModel(str_repeat('b', 32), '{"second":true}', self::at('2031-05-14 13:00:00'));

        $this->analyses()->saveAll([
            $entryId => new StoredEntryAnalysisModel(str_repeat('a', 32), '{}', self::at('2031-05-14 12:00:00')),
        ]);
        $this->analyses()->saveAll([$entryId => $second]);

        self::assertSame(1, $this->countRows());
        self::assertEquals($second, $this->readOnlyWindowRow()->storedAnalysis);
    }

    public function testSavingTheSameAnalysisAgainKeepsTheFirstAnalysisTime(): void
    {
        $entryId = $this->buildEntry()->requireId();
        $first = new StoredEntryAnalysisModel(str_repeat('a', 32), '{"same":true}', self::at('2031-05-14 12:00:00'));
        $again = new StoredEntryAnalysisModel(str_repeat('a', 32), '{"same":true}', self::at('2031-05-14 12:05:00'));

        $this->analyses()->saveAll([$entryId => $first]);
        $this->analyses()->saveAll([$entryId => $again]);

        self::assertEquals($first, $this->readOnlyWindowRow()->storedAnalysis);
    }

    public function testSavingAnotherPayloadForTheSameInputOverwritesTheRow(): void
    {
        $entryId = $this->buildEntry()->requireId();
        $first = new StoredEntryAnalysisModel(str_repeat('a', 32), '{"same":true}', self::at('2031-05-14 12:00:00'));
        $repaired = new StoredEntryAnalysisModel(str_repeat('a', 32), '{"Same":true}', self::at('2031-05-14 12:05:00'));

        $this->analyses()->saveAll([$entryId => $first]);
        $this->analyses()->saveAll([$entryId => $repaired]);

        self::assertEquals($repaired, $this->readOnlyWindowRow()->storedAnalysis);
    }

    public function testAnEntryDeletedBeforeTheSaveIsSkipped(): void
    {
        $entryId = $this->buildEntry()->requireId();

        $this->analyses()->saveAll([
            $entryId => new StoredEntryAnalysisModel(str_repeat('a', 32), '{}', self::at('2031-05-14 12:00:00')),
            $entryId + 999 => new StoredEntryAnalysisModel(str_repeat('c', 32), '{}', self::at('2031-05-14 12:00:00')),
        ]);

        self::assertSame(1, $this->countRows());
    }

    public function testAnEntryDeletedInTheSecondBatchIsSkippedAndTheFirstBatchSaved(): void
    {
        $fixtures = new TrendingFixtures($this->entityManager);
        $feed = $fixtures->feed('analysed');
        $entries = [];
        for ($index = 0; $index < 121; ++$index) {
            $entries[] = $fixtures->entry($feed, 'Hafenstreik Meldung ' . $index, '2031-05-14 09:00:00');
        }
        $fixtures->flush();
        $entryIds = TrendingFixtures::entryIds($entries);
        $this->entityManager->getConnection()->executeStatement('DELETE FROM entry WHERE id = ?', [$entryIds[120]]);

        $this->analyses()->saveAll(array_fill_keys(
            $entryIds,
            new StoredEntryAnalysisModel(str_repeat('a', 32), '{}', self::at('2031-05-14 12:00:00')),
        ));

        self::assertSame(\array_slice($entryIds, 0, 120), $this->savedEntryIds());
    }

    public function testSavingOnlyEntriesDeletedSinceSavesNothing(): void
    {
        $entryId = $this->buildEntry()->requireId();
        $this->entityManager->getConnection()->executeStatement('DELETE FROM entry WHERE id = ?', [$entryId]);

        $this->analyses()->saveAll([
            $entryId => new StoredEntryAnalysisModel(str_repeat('a', 32), '{}', self::at('2031-05-14 12:00:00')),
            $entryId + 999 => new StoredEntryAnalysisModel(str_repeat('c', 32), '{}', self::at('2031-05-14 12:00:00')),
        ]);

        self::assertSame(0, $this->countRows());
    }

    public function testDeletingTheEntryDeletesItsAnalysis(): void
    {
        $entryId = $this->buildEntry()->requireId();
        $this->analyses()->saveAll([
            $entryId => new StoredEntryAnalysisModel(str_repeat('a', 32), '{}', self::at('2031-05-14 12:00:00')),
        ]);

        $this->entityManager->getConnection()->executeStatement('DELETE FROM entry WHERE id = ?', [$entryId]);

        self::assertSame(0, $this->countRows());
    }

    private function buildEntry(): Entry
    {
        $fixtures = new TrendingFixtures($this->entityManager);
        $entry = $fixtures->entry($fixtures->feed('analysed'), 'Hafenstreik legt Hamburg lahm', '2031-05-14 09:00:00');
        $fixtures->flush();

        return $entry;
    }

    private function readOnlyWindowRow(): WindowRowModel
    {
        $rows = iterator_to_array(
            (new TrendingEntryRepository($this->entityManager))->windowEntries(
                (new TrendingFixtures($this->entityManager))->owner()->requireId(),
                self::at('2031-05-13 12:00:00'),
            ),
            false,
        );
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /** @return list<int> ascending */
    private function savedEntryIds(): array
    {
        /** @var list<int|string> $entryIds */
        $entryIds = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT entry_id FROM trending_entry_analysis ORDER BY entry_id',
        );

        return array_map(intval(...), $entryIds);
    }

    private function countRows(): int
    {
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM trending_entry_analysis');
        \assert(is_numeric($count));

        return (int) $count;
    }

    private function analyses(): TrendingEntryAnalysisRepository
    {
        return new TrendingEntryAnalysisRepository($this->registry());
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
