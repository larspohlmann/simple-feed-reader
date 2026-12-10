<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Operations\Backup\BackupLineSerializer;

trait SerializesBackupLines
{
    private static function lines(): BackupLineSerializer
    {
        $lines = self::getContainer()->get(BackupLineSerializer::class);
        self::assertInstanceOf(BackupLineSerializer::class, $lines);

        return $lines;
    }
}
