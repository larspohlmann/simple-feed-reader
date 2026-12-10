<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Content\Transcript\TranscriptSweep;
use App\Service\Operations\Worker\CompleteQueuedTranscripts;
use App\Tests\DbTestCase;
use App\Tests\Support\RecordingLogger;

final class CompleteQueuedTranscriptsTest extends DbTestCase
{
    public function testFiringSweepsAndLogsTheReport(): void
    {
        $sweep = self::getContainer()->get(TranscriptSweep::class);
        self::assertInstanceOf(TranscriptSweep::class, $sweep);
        $logger = new RecordingLogger();
        $task = new CompleteQueuedTranscripts($sweep, $logger);

        $task();

        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0]['level']);
        self::assertSame('Worker transcript sweep finished.', $logger->records[0]['message']);
        self::assertSame(['claimed' => 0, 'filled' => 0], $logger->records[0]['context']['report']);
    }
}
