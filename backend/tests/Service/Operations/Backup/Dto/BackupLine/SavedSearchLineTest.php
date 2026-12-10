<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\SavedSearch;
use App\Service\Operations\Backup\Dto\BackupLine\SavedSearchLine;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SavedSearchLineTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testItWritesItsLineInTheBackupFormat(): void
    {
        $savedSearch = new SavedSearch(BackupLineRecords::user(), 'climate', true, false);
        $savedSearch->setPosition(4);

        self::assertSame(
            '{"kind":"savedSearch","term":"climate","wholeWord":true,"phrase":false,"position":4}',
            self::lines()->formatLine(SavedSearchLine::fromSavedSearch($savedSearch)),
        );
    }
}
