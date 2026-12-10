<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Curation\YourStream\YourStreamWordSweep;
use App\Service\Operations\Worker\RefreshYourStreamWords;
use App\Tests\DbTestCase;
use App\Tests\Support\RecordingLogger;

final class RefreshYourStreamWordsTest extends DbTestCase
{
    public function testFiringRunsTheSweepAndLogsTheReport(): void
    {
        $logger = new RecordingLogger();
        $sweep = self::getContainer()->get(YourStreamWordSweep::class);
        self::assertInstanceOf(YourStreamWordSweep::class, $sweep);

        (new RefreshYourStreamWords($sweep, $logger))();

        self::assertCount(1, $logger->records);
        self::assertSame('Worker your-stream words refresh finished.', $logger->records[0]['message']);
        self::assertSame(
            ['due' => 0, 'checked' => 0, 'built' => 0, 'failed' => 0],
            $logger->records[0]['context']['report'],
        );
    }
}
