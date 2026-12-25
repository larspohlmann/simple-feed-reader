<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\EpubExport;
use App\Enum\EpubExportStatus;
use App\Repository\Exception\RecordNotFoundException;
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
        $book = $this->buildBookPath($export);

        return is_file($book) ? $book : null;
    }

    /** @throws RecordNotFoundException unless the export is ready and its file is there */
    public function requireBook(EpubExport $export): string
    {
        $book = $export->getStatus() === EpubExportStatus::Ready ? $this->findBook($export) : null;

        return $book ?? throw new RecordNotFoundException('No such book.');
    }

    /**
     * @param \Closure(string): void $write writes the book to the path it is given
     *
     * @return int the book's size in bytes
     */
    public function saveBook(EpubExport $export, \Closure $write): int
    {
        $book = $this->buildBookPath($export);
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
        return is_file($this->buildImagePath($export, $imageUrl));
    }

    public function findImage(EpubExport $export, string $imageUrl): ?string
    {
        $image = $this->buildImagePath($export, $imageUrl);

        return is_file($image) && filesize($image) > 0 ? $image : null;
    }

    /** Null bytes mark the image as missing. */
    public function saveImage(EpubExport $export, string $imageUrl, ?string $jpegBytes): void
    {
        $this->filesystem->dumpFile($this->buildImagePath($export, $imageUrl), $jpegBytes ?? '');
    }

    public function removePreparation(EpubExport $export): void
    {
        $this->filesystem->remove($this->buildWorkDirectory($export));
    }

    public function removeExport(int $userId, int $exportId): void
    {
        $this->filesystem->remove($this->buildExportDirectory($userId, $exportId));
    }

    public function removeAllForUser(int $userId): void
    {
        $this->filesystem->remove($this->buildUserDirectory($userId));
    }

    private function buildUserDirectory(int $userId): string
    {
        return $this->directory . '/' . $userId;
    }

    private function buildExportDirectory(int $userId, int $exportId): string
    {
        return $this->buildUserDirectory($userId) . '/' . $exportId;
    }

    private function buildDirectory(EpubExport $export): string
    {
        return $this->buildExportDirectory($export->getUser()->requireId(), $export->requireId());
    }

    private function buildBookPath(EpubExport $export): string
    {
        return $this->buildDirectory($export) . '/book.epub';
    }

    private function buildWorkDirectory(EpubExport $export): string
    {
        return $this->buildDirectory($export) . '/work';
    }

    private function buildImagePath(EpubExport $export, string $imageUrl): string
    {
        return $this->buildWorkDirectory($export) . '/images/' . sha1($imageUrl) . '.jpg';
    }
}
