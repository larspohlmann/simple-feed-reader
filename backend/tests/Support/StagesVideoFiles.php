<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use PHPUnit\Framework\Attributes\After;

/** Staged videos backed by real temporary files, which are removed after the test. */
trait StagesVideoFiles
{
    /** @var list<string> */
    private array $videoFiles = [];

    #[After]
    protected function removeVideoFiles(): void
    {
        foreach ($this->videoFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->videoFiles = [];
    }

    private function stagedVideo(string $bytes, ?VideoFactsModel $facts = null): StagedVideoModel
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'video');
        file_put_contents($path, $bytes);
        $this->videoFiles[] = $path;
        $facts ??= new VideoFactsModel(640, 360, 1500);

        return new StagedVideoModel('clip', 1, 'video/mp4', $path, \strlen($bytes), $facts);
    }
}
