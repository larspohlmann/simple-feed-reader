<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Tests\Support\SerializesBackupLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FooterLineTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testAnAbsentKindCountsZeroAndEveryKindKeepsItsPlace(): void
    {
        self::assertSame(
            '{"kind":"footer","counts":{"tag":0,"label":0,"savedSearch":0,"feed":0,"subscription":0,"entry":4,'
            . '"entryState":2,"entryShare":0}}',
            self::lines()->formatLine(
                FooterLine::fromCounts([BackupSchema::KIND_ENTRY_STATE => 2, BackupSchema::KIND_ENTRY => 4]),
            ),
        );
    }
}
