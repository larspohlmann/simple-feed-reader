<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Library\EpubExport\EpubExportFiles;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/** For a test case: export files on a storage that refuses every removal. */
trait RefusesEpubRemovals
{
    private function buildUnremovableEpubFiles(): EpubExportFiles
    {
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('remove')->willThrowException(new IOException('The storage refuses to remove.'));

        return new EpubExportFiles($filesystem, sys_get_temp_dir() . '/epub-exports-unremovable');
    }
}
