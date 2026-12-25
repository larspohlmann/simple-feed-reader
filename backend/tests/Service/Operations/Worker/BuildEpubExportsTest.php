<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Library\EpubExport\EpubExportSweep;
use App\Service\Library\EpubExport\Model\EpubExportSweepReportModel;
use App\Service\Operations\Worker\BuildEpubExports;
use App\Tests\DbTestCase;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\SeedsEpubExports;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class BuildEpubExportsTest extends DbTestCase
{
    use ClockSensitiveTrait;
    use SeedsEpubExports;

    private const string SWEEP_NOW = '2026-12-25 10:00:00';

    /**
     * The sweep starts a step with five seconds left, so how far the worker's clock may lag shows its budget.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function workerClocks(): iterable
    {
        yield 'twenty seconds leave room for a step' => ['-15 seconds', 1];
        yield 'one second less does not' => ['-16 seconds', 0];
    }

    #[DataProvider('workerClocks')]
    public function testTheSweepGetsTwentySecondsFromNow(string $lag, int $steps): void
    {
        $sweepClock = self::mockTime(self::SWEEP_NOW);
        $this->seedEpubExport('2026-12-25 09:00:00');
        $logger = new RecordingLogger();
        $task = new BuildEpubExports($this->sweep(), new MockClock($sweepClock->now()->modify($lag)), $logger);

        $report = $task();

        self::assertInstanceOf(EpubExportSweepReportModel::class, $report);
        self::assertSame($steps, $report->steps);
        $record = $logger->records[array_key_last($logger->records) ?? 0];
        self::assertSame('info', $record['level']);
        self::assertSame('Worker EPUB export sweep finished.', $record['message']);
        self::assertSame(['steps' => $steps, 'finished' => $steps], $record['context']['report']);
    }

    private function sweep(): EpubExportSweep
    {
        $sweep = self::getContainer()->get(EpubExportSweep::class);
        self::assertInstanceOf(EpubExportSweep::class, $sweep);

        return $sweep;
    }
}
