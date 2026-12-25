<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Entity\EpubExport;
use App\Entity\User;
use App\Service\Library\EpubExport\EpubExportFiles;
use App\Tests\Support\AssignsEntityIds;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class EpubExportFilesTest extends TestCase
{
    use AssignsEntityIds;

    private const string IMAGE = 'https://example.com/picture.png';

    private string $directory;
    private EpubExportFiles $files;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/epub-exports-' . bin2hex(random_bytes(6));
        $this->files = new EpubExportFiles(new Filesystem(), $this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testASavedBookIsFoundWithItsSize(): void
    {
        $export = $this->export(1, 2);
        self::assertNull($this->files->findBook($export));

        $bytes = $this->files->saveBook($export, static function (string $path): void {
            file_put_contents($path, 'book');
        });

        self::assertSame(4, $bytes);
        self::assertSame($this->directory . '/1/2/book.epub', $this->files->findBook($export));
        self::assertStringEqualsFile($this->directory . '/1/2/book.epub', 'book');
    }

    public function testABrokenWriteLeavesNoBook(): void
    {
        $export = $this->export(1, 2);

        try {
            $this->files->saveBook($export, static function (string $path): void {
                file_put_contents($path, 'half');
                throw new \RuntimeException('disk full');
            });
            self::fail('The failure of the writer must reach the caller.');
        } catch (\RuntimeException $exception) {
            self::assertSame('disk full', $exception->getMessage());
        }

        self::assertNull($this->files->findBook($export));
        self::assertSame([], glob($this->directory . '/1/2/*'));
    }

    public function testAMissingImageIsRememberedAsMissing(): void
    {
        $export = $this->export(1, 2);
        self::assertFalse($this->files->hasImage($export, self::IMAGE));

        $this->files->saveImage($export, self::IMAGE, null);

        self::assertTrue($this->files->hasImage($export, self::IMAGE));
        self::assertNull($this->files->findImage($export, self::IMAGE));
    }

    public function testASavedImageIsFound(): void
    {
        $export = $this->export(1, 2);

        $this->files->saveImage($export, self::IMAGE, 'jpeg');

        $path = $this->directory . '/1/2/work/images/' . sha1(self::IMAGE) . '.jpg';
        self::assertSame($path, $this->files->findImage($export, self::IMAGE));
        self::assertStringEqualsFile($path, 'jpeg');
    }

    public function testRemovingThePreparationKeepsTheBook(): void
    {
        $export = $this->export(1, 2);
        $this->saveBook($export);
        $this->files->saveImage($export, self::IMAGE, 'jpeg');

        $this->files->removePreparation($export);

        self::assertDirectoryDoesNotExist($this->directory . '/1/2/work');
        self::assertNotNull($this->files->findBook($export));
    }

    public function testRemovingAnExportLeavesTheUsersOthers(): void
    {
        $removed = $this->export(1, 2);
        $other = $this->export(1, 3);
        $this->saveBook($removed);
        $this->saveBook($other);

        $this->files->removeExport(1, 2);

        self::assertDirectoryDoesNotExist($this->directory . '/1/2');
        self::assertNotNull($this->files->findBook($other));
    }

    public function testRemovingAUserLeavesTheOthers(): void
    {
        $removed = $this->export(1, 2);
        $other = $this->export(11, 3);
        $this->saveBook($removed);
        $this->saveBook($other);

        $this->files->removeAllForUser(1);

        self::assertDirectoryDoesNotExist($this->directory . '/1');
        self::assertNotNull($this->files->findBook($other));
    }

    private function saveBook(EpubExport $export): void
    {
        $this->files->saveBook($export, static function (string $path): void {
            file_put_contents($path, 'book');
        });
    }

    private function export(int $userId, int $exportId): EpubExport
    {
        $user = self::withId(new User('files@example.com', new \DateTimeImmutable('2026-12-25 10:00:00')), $userId);

        return self::withId(
            new EpubExport($user, 'Saved', 'saved.epub', 1, new \DateTimeImmutable('2026-12-25 10:00:00')),
            $exportId,
        );
    }
}
