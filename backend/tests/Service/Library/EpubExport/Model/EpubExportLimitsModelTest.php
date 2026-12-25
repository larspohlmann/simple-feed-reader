<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport\Model;

use App\Service\Library\EpubExport\Model\EpubExportLimitsModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EpubExportLimitsModelTest extends TestCase
{
    public function testTheOldestDateIsTheAgeBeforeNow(): void
    {
        $limits = new EpubExportLimitsModel(7, 25);

        self::assertEquals(
            new \DateTimeImmutable('2026-12-18 10:00:00'),
            $limits->findOldestDate(new \DateTimeImmutable('2026-12-25 10:00:00')),
        );
    }

    public function testAnyAgeHasNoOldestDate(): void
    {
        $limits = new EpubExportLimitsModel(null, 25);

        self::assertNull($limits->findOldestDate(new \DateTimeImmutable('2026-12-25 10:00:00')));
    }

    #[DataProvider('refusedLimits')]
    public function testAValueThatIsNotOfferedThrows(?int $maxAgeDays, int $maxArticles): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EpubExportLimitsModel($maxAgeDays, $maxArticles);
    }

    /** @return iterable<string, array{?int, int}> */
    public static function refusedLimits(): iterable
    {
        yield 'two days' => [2, 25];
        yield 'thirty articles' => [7, 30];
    }
}
