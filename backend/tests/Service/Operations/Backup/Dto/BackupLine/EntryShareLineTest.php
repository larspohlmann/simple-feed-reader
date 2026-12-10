<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EntryShareLineTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testItWritesTheShareInstantInUtc(): void
    {
        $entry = BackupLineRecords::entry();
        $sharedAt = new \DateTimeImmutable('2026-08-05T09:15:00+02:00');

        self::assertSame(
            sprintf(
                '{"kind":"entryShare","feedUrl":"https://one.example/rss","guidHash":"%s",'
                . '"sharedAt":"2026-08-05T07:15:00+00:00"}',
                $entry->getGuidHash(),
            ),
            self::lines()->formatLine(EntryShareLine::fromEntry($entry, $sharedAt, 'https://one.example/rss')),
        );
    }
}
