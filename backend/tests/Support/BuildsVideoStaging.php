<?php

declare(strict_types=1);

namespace App\Tests\Support;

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
        int $maxBytesPerUser = 1_000_000_000,
        int $minFreeBytes = 0,
    ): VideoStaging {
        return new VideoStaging($store, $maxBytesPerUser, $minFreeBytes);
    }

    private static function videoDirectory(): string
    {
        return sys_get_temp_dir() . '/staged-videos-' . bin2hex(random_bytes(8));
    }
}
