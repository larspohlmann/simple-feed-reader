<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\EpubExport;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * <directory>/<userId>/<exportId>/ holds book.epub and, until it is written, work/.
 * An empty image file marks an image that could not be loaded.
 */
final readonly class EpubExportFiles
{
    public function __construct(
        private Filesystem $filesystem,
        private string $directory,
    ) {
    }

    public function findBook(EpubExport $export): ?string
    {
        $book = $this->bookPath($export);

        return is_file($book) ? $book : null;
    }

    /**
     * @param \Closure(string): void $write writes the book to the path it is given
     *
     * @return int the book's size in bytes
     */
    public function saveBook(EpubExport $export, \Closure $write): int
    {
        $book = $this->bookPath($export);
        $part = $book . '.part';
        $this->filesystem->mkdir(\dirname($book));
        try {
            $write($part);
            $this->filesystem->rename($part, $book, true);
        } finally {
            $this->filesystem->remove($part);
        }
        $bytes = filesize($book);
        if ($bytes === false) {
            throw new IOException('The written book cannot be read.', path: $book);
        }

        return $bytes;
    }

    /** Whether the image was loaded or marked missing. */
    public function hasImage(EpubExport $export, string $imageUrl): bool
    {
        return is_file($this->imagePath($export, $imageUrl));
    }

    public function findImage(EpubExport $export, string $imageUrl): ?string
    {
        $image = $this->imagePath($export, $imageUrl);

        return is_file($image) && filesize($image) > 0 ? $image : null;
    }

    /** Null bytes mark the image as missing. */
    public function saveImage(EpubExport $export, string $imageUrl, ?string $jpegBytes): void
    {
        $this->filesystem->dumpFile($this->imagePath($export, $imageUrl), $jpegBytes ?? '');
    }

    public function removePreparation(EpubExport $export): void
    {
        $this->filesystem->remove($this->workDirectory($export));
    }

    public function removeExport(int $userId, int $exportId): void
    {
        $this->filesystem->remove($this->exportDirectory($userId, $exportId));
    }

    public function removeAllForUser(int $userId): void
    {
        $this->filesystem->remove($this->userDirectory($userId));
    }

    private function userDirectory(int $userId): string
    {
        return $this->directory . '/' . $userId;
    }

    private function exportDirectory(int $userId, int $exportId): string
    {
        return $this->userDirectory($userId) . '/' . $exportId;
    }

    private function directoryFor(EpubExport $export): string
    {
        return $this->exportDirectory($export->getUser()->requireId(), $export->requireId());
    }

    private function bookPath(EpubExport $export): string
    {
        return $this->directoryFor($export) . '/book.epub';
    }

    private function workDirectory(EpubExport $export): string
    {
        return $this->directoryFor($export) . '/work';
    }

    private function imagePath(EpubExport $export, string $imageUrl): string
    {
        return $this->workDirectory($export) . '/images/' . sha1($imageUrl) . '.jpg';
    }
}
