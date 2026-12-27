<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Model;

use App\Service\Curation\Trending\Model\NewSourcesModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NewSourcesModelTest extends TestCase
{
    #[DataProvider('counts')]
    public function testAStoryIsRisingFromThreeNewSourcesOn(int $count, bool $rising): void
    {
        $newSources = new NewSourcesModel($count, new \DateTimeImmutable('2031-05-14 08:00:00'));

        self::assertSame($rising, $newSources->isRising());
    }

    /** @return iterable<string, array{int, bool}> */
    public static function counts(): iterable
    {
        yield 'one below the threshold' => [2, false];
        yield 'at the threshold' => [3, true];
    }
}
