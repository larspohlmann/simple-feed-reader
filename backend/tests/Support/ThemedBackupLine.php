<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\Theme;
use App\Service\Operations\Backup\Dto\BackupLine\BackupLineInterface;

final readonly class ThemedBackupLine implements BackupLineInterface
{
    public function __construct(public Theme $theme)
    {
    }
}
