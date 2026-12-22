<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Social\Media\Model\VideoStorageLimitsModel;
use App\Service\Social\Media\StagedVideoStore;
use App\Service\Social\Media\VideoStaging;
use Psr\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;

trait BuildsVideoStaging
{
    private function videoStore(string $directory, ClockInterface $clock): StagedVideoStore
    {
        return new StagedVideoStore(new Filesystem(), $clock, $directory);
    }

    private function videoStaging(
        StagedVideoStore $store,
        VideoStorageLimitsModel $limits = new VideoStorageLimitsModel(minFreeBytes: 0),
    ): VideoStaging {
        return new VideoStaging($store, $limits);
    }

    private static function videoDirectory(): string
    {
        return sys_get_temp_dir() . '/staged-videos-' . bin2hex(random_bytes(8));
    }
}
