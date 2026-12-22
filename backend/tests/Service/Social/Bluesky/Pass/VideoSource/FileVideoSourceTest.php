<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky\Pass\VideoSource;

use App\Service\Social\Bluesky\Pass\VideoSource\FileVideoSource;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Tests\Support\TemporaryUpload;
use PHPUnit\Framework\TestCase;

final class FileVideoSourceTest extends TestCase
{
    private const int MEGABYTE = 1_048_576;

    private TemporaryUpload $upload;

    protected function setUp(): void
    {
        $this->upload = TemporaryUpload::ofSize(40 * self::MEGABYTE);
    }

    protected function tearDown(): void
    {
        $this->upload->remove();
    }

    public function testReadingAPartTakesThePartsMemoryNotTheFiles(): void
    {
        $video = new StagedVideoModel(
            'clip',
            1,
            'video/mp4',
            $this->upload->path,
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
