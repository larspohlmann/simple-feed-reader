<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\EpubExport;
use App\Entity\User;
use App\Enum\EpubExportStatus;
use PHPUnit\Framework\TestCase;

final class EpubExportTest extends TestCase
{
    public function testANewExportIsQueued(): void
    {
        $export = $this->export();

        self::assertSame(EpubExportStatus::Queued, $export->getStatus());
        self::assertTrue($export->isUnfinished());
        self::assertSame(0, $export->getStarts());
        self::assertNull($export->getSizeBytes());
    }

    public function testAStartTurnsItToPreparingAndCounts(): void
    {
        $export = $this->export();

        $export->recordStart();

        self::assertSame(EpubExportStatus::Preparing, $export->getStatus());
        self::assertSame(1, $export->getStarts());
        self::assertTrue($export->isUnfinished());
    }

    public function testPreparingAnArticleCountsNoStartOfTheBook(): void
    {
        $export = $this->export();

        $export->markPreparing();

        self::assertSame(EpubExportStatus::Preparing, $export->getStatus());
        self::assertSame(0, $export->getStarts());
        self::assertTrue($export->isUnfinished());
    }

    public function testFinishStoresCountAndSize(): void
    {
        $export = $this->export();

        $export->finish(2, 4096);

        self::assertSame(EpubExportStatus::Ready, $export->getStatus());
        self::assertSame(2, $export->getArticleCount());
        self::assertSame(4096, $export->getSizeBytes());
        self::assertFalse($export->isUnfinished());
    }

    public function testRequeueingAFailedExportClearsTheStarts(): void
    {
        $export = $this->export();
        $export->recordStart();
        $export->fail();
        self::assertSame(EpubExportStatus::Failed, $export->getStatus());
        self::assertFalse($export->isUnfinished());

        $export->requeue();

        self::assertSame(EpubExportStatus::Queued, $export->getStatus());
        self::assertSame(0, $export->getStarts());
    }

    private function export(): EpubExport
    {
        return new EpubExport(
            new User('reader@example.com', new \DateTimeImmutable('2026-12-01 00:00:00')),
            'Saved articles',
            'saved-articles.epub',
            3,
            new \DateTimeImmutable('2026-12-25 10:00:00'),
        );
    }
}
