<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * The categories of one seeding pass, in popularity tiers after dev's category usage on 2026-12-06: eleven used over
 * a thousand times each, a long tail used once. A once-used category is a fresh id until those run out.
 */
final class CategoryPool
{
    /** [rows that draw from the tier, categories in it]; the last tier hands out each category once */
    private const array TIERS = [[21_327, 11], [86_060, 390], [67_329, 1_681], [49_502, 5_504], [26_182, 10_129]];

    private const int ONCE_USED = 25_247;

    private const int UNUSED = 8_455;

    /** @var non-empty-list<array{int, int, int}> [rows, first id, last id] */
    private array $tierRanges;

    private int $nextOnceUsedId;

    public function __construct(private readonly SeedRandom $random)
    {
        $firstId = 1;
        $tierRanges = [];
        foreach (self::TIERS as [$rows, $categories]) {
            $tierRanges[] = [$rows, $firstId, $firstId + $categories - 1];
            $firstId += $categories;
        }
        $this->tierRanges = $tierRanges;
        $this->nextOnceUsedId = $firstId;
    }

    public static function countCategories(): int
    {
        return array_sum(array_column(self::TIERS, 1)) + self::ONCE_USED + self::UNUSED;
    }

    public function pickCategoryId(): int
    {
        $lastOnceUsedId = self::countCategories() - self::UNUSED;
        if ($this->nextOnceUsedId <= $lastOnceUsedId && $this->random->isChance(0.09)) {
            return $this->nextOnceUsedId++;
        }

        return $this->random->pickInRanges($this->tierRanges);
    }
}
