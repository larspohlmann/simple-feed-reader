<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use PHPUnit\Framework\Attributes\After;
use Symfony\Component\Filesystem\Filesystem;

/** A user's directory in the configured export directory, which is this worker's own. For a kernel test case. */
trait LeavesEpubFiles
{
    /** @var list<string> */
    private array $leftEpubDirectories = [];

    #[After]
    protected function removeEpubFiles(): void
    {
        (new Filesystem())->remove($this->leftEpubDirectories);
    }

    /** @return string the user's directory */
    private function leaveEpubFile(User $user): string
    {
        $directory = $this->removeEpubFilesLater($user);
        (new Filesystem())->dumpFile($directory . '/1/book.epub', 'book');

        return $directory;
    }

    /** @return string the user's directory */
    private function removeEpubFilesLater(User $user): string
    {
        $exportDirectory = self::getContainer()->getParameter('epub_export_directory');
        $directory = $exportDirectory . '/' . $user->requireId();
        $this->leftEpubDirectories[] = $directory;

        return $directory;
    }
}
