<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky\Pass\VideoSource;

use App\Service\Social\Bluesky\Pass\VideoSource\FileVideoSource;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use PHPUnit\Framework\TestCase;

final class FileVideoSourceTest extends TestCase
{
    private const int MEGABYTE = 1_048_576;

    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'video');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testReadingAPartTakesThePartsMemoryNotTheFiles(): void
    {
        $file = fopen($this->path, 'wb');
        self::assertNotFalse($file);
        for ($megabyte = 0; $megabyte < 40; ++$megabyte) {
            fwrite($file, str_repeat('v', self::MEGABYTE));
        }
        fclose($file);
        $video = new StagedVideoModel(
            'clip',
            1,
            'video/mp4',
            $this->path,
            40 * self::MEGABYTE,
            new VideoFactsModel(null, null, null),
        );
        $source = new FileVideoSource($video);
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $part = $source->readPart(20 * self::MEGABYTE, self::MEGABYTE);

        self::assertSame(self::MEGABYTE, \strlen($part));
        self::assertLessThan(3 * self::MEGABYTE, memory_get_peak_usage() - $before);
    }
}
