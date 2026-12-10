<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Operations\Worker\RefreshProfileImages;
use App\Service\Social\Social\ProfileImageSweep;
use App\Tests\DbTestCase;
use App\Tests\Support\RecordingLogger;

final class RefreshProfileImagesTest extends DbTestCase
{
    public function testFiringSweepsAndLogsTheReport(): void
    {
        $sweep = self::getContainer()->get(ProfileImageSweep::class);
        self::assertInstanceOf(ProfileImageSweep::class, $sweep);
        $logger = new RecordingLogger();

        (new RefreshProfileImages($sweep, $logger))();

        self::assertCount(1, $logger->records);
        self::assertSame('Worker profile picture sweep finished.', $logger->records[0]['message']);
        self::assertSame(['checked' => 0, 'changed' => 0], $logger->records[0]['context']['report']);
    }
}
