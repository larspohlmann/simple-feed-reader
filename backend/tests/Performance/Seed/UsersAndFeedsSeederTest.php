<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class UsersAndFeedsSeederTest extends TestCase
{
    private const int DRAWS = 9_020;

    private UsersAndFeedsSeeder $seeder;

    private SeedContext $context;

    protected function setUp(): void
    {
        $this->seeder = new UsersAndFeedsSeeder();
        $this->context = new SeedContext(
            new BulkInserter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])),
            new SeedRandom(),
            new \DateTimeImmutable('2026-12-06 00:00:00', new \DateTimeZone('UTC')),
        );
    }

    public function testTheMainUsersStampsFollowTheDevWeights(): void
    {
        $shares = $this->drawShares(PerfDataset::MAIN_USER_ID);

        self::assertSame([
            '',
            '2026-11-25 19:55:00',
            '2026-11-25 19:55:10',
            '2026-11-25 19:55:20',
            '2026-11-25 20:06:40',
            '2026-11-30 20:00:00',
        ], array_keys($shares));
        self::assertEqualsWithDelta(473 / 902, $shares['2026-11-30 20:00:00'], 0.02);
        self::assertEqualsWithDelta(409 / 902, $shares['2026-11-25 20:06:40'], 0.02);
        self::assertEqualsWithDelta(9 / 902, $shares['2026-11-25 19:55:00'], 0.005);
        self::assertEqualsWithDelta(3 / 902, $shares[''], 0.003);
    }

    public function testASingleStampConvertsToItsDayBeforeTheSeedDate(): void
    {
        self::assertSame(['2026-11-27 00:00:00' => 1.0], $this->drawShares(3));
    }

    public function testAUserWhoNeverMarkedReadGetsNull(): void
    {
        self::assertNull($this->seeder->pickMarkedReadUntil($this->context, 4));
        self::assertSame(['' => 1.0], $this->drawShares(4));
    }

    public function testTheSecondUsersNeverShareIsSmall(): void
    {
        $shares = $this->drawShares(2);

        self::assertSame(['', '2026-09-15 00:00:00'], array_keys($shares));
        self::assertEqualsWithDelta(2 / 196, $shares[''], 0.005);
    }

    public function testTheSameSeedDrawsTheSameStamps(): void
    {
        $other = new SeedContext($this->context->inserter, new SeedRandom(), $this->context->seededOn);

        for ($index = 0; $index < 50; ++$index) {
            self::assertSame(
                $this->seeder->pickMarkedReadUntil($this->context, PerfDataset::MAIN_USER_ID),
                $this->seeder->pickMarkedReadUntil($other, PerfDataset::MAIN_USER_ID),
            );
        }
    }

    /** @return array<string, float> stamp ('' for never) => its share of the draws, sorted by stamp */
    private function drawShares(int $userId): array
    {
        $counts = [];
        for ($index = 0; $index < self::DRAWS; ++$index) {
            $stamp = $this->seeder->pickMarkedReadUntil($this->context, $userId) ?? '';
            $counts[$stamp] = ($counts[$stamp] ?? 0) + 1;
        }
        ksort($counts);

        return array_map(static fn (int $count): float => $count / self::DRAWS, $counts);
    }
}
