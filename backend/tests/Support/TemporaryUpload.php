<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/** A file on disk to upload, written a block at a time so a large one costs no memory. */
final readonly class TemporaryUpload
{
    private const int BLOCK_BYTES = 1024 * 1024;

    private function __construct(private string $path)
    {
    }

    public static function ofSize(int $bytes): self
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        $file = fopen($path, 'w') ?: throw new \RuntimeException('Cannot write the upload.');
        for ($written = 0; $written < $bytes; $written += self::BLOCK_BYTES) {
            fwrite($file, str_repeat('v', min(self::BLOCK_BYTES, $bytes - $written)));
        }
        fclose($file);

        return new self($path);
    }

    public function buildForm(string $description): FormDataPart
    {
        return new FormDataPart([
            'file' => DataPart::fromPath($this->path, 'video.mp4', 'video/mp4'),
            'description' => $description,
        ]);
    }

    public function contents(): string
    {
        return (string) file_get_contents($this->path);
    }

    public function remove(): void
    {
        unlink($this->path);
    }
}
