<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Social\Media\Model\VideoStorageLimitsModel;
use App\Service\Social\Media\VideoFiles;
use App\Service\Social\Media\VideoSizeCap;
use App\Service\Social\Media\VideoUploads;
use Psr\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;

trait BuildsVideoUploads
{
    private function videoUploads(
        string $directory,
        ClockInterface $clock,
        VideoStorageLimitsModel $limits = new VideoStorageLimitsModel(minFreeBytes: 0),
    ): VideoUploads {
        return new VideoUploads(new VideoFiles(new Filesystem(), $directory), new VideoSizeCap(), $limits, $clock);
    }

    private static function videoDirectory(): string
    {
        return sys_get_temp_dir() . '/video-uploads-' . bin2hex(random_bytes(8));
    }
}
