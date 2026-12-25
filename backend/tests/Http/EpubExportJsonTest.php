<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\EpubExport;
use App\Entity\User;
use App\Http\EpubExportJson;
use App\Tests\Support\AssignsEntityIds;
use PHPUnit\Framework\TestCase;

final class EpubExportJsonTest extends TestCase
{
    use AssignsEntityIds;

    public function testAnUnfinishedExportShowsItsCountedArticles(): void
    {
        self::assertSame(
            [
                'id' => 7,
                'name' => 'Kept',
                'status' => 'queued',
                'articleCount' => 3,
                'preparedCount' => 2,
                'sizeBytes' => null,
                'createdAt' => '2026-12-25T10:00:00+00:00',
            ],
            EpubExportJson::one($this->export(7), [7 => 2]),
        );
    }

    public function testAnExportWithoutCountedArticlesHasNonePrepared(): void
    {
        self::assertSame(0, EpubExportJson::one($this->export(7), [])['preparedCount']);
    }

    public function testAReadyExportHasAllItsArticlesPrepared(): void
    {
        $export = $this->export(7);
        $export->finish(2, 1234);

        $json = EpubExportJson::one($export, []);

        self::assertSame('ready', $json['status']);
        self::assertSame(2, $json['articleCount']);
        self::assertSame(2, $json['preparedCount']);
        self::assertSame(1234, $json['sizeBytes']);
    }

    public function testAFailedExportShowsItsCountedArticles(): void
    {
        $export = $this->export(7);
        $export->fail();

        self::assertSame(1, EpubExportJson::one($export, [7 => 1])['preparedCount']);
    }

    public function testTheListKeepsTheOrderItIsGiven(): void
    {
        $json = EpubExportJson::list([$this->export(9), $this->export(7)], [7 => 1]);

        self::assertSame([9, 7], array_column($json['exports'], 'id'));
        self::assertSame([0, 1], array_column($json['exports'], 'preparedCount'));
    }

    private function export(int $id): EpubExport
    {
        return self::withId(
            new EpubExport(
                new User('epub-json@example.com', new \DateTimeImmutable('2026-01-01')),
                'Kept',
                'kept.epub',
                3,
                new \DateTimeImmutable('2026-12-25 10:00:00', new \DateTimeZone('UTC')),
            ),
            $id,
        );
    }
}
