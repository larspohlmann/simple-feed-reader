<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use Random\Engine\Mt19937;
use Random\Randomizer;

final readonly class SeedRandom
{
    private Randomizer $randomizer;

    public function __construct(int $seed = 2755)
    {
        $this->randomizer = new Randomizer(new Mt19937($seed));
    }

    public function pickInt(int $min, int $max): int
    {
        return $this->randomizer->getInt($min, $max);
    }

    public function isChance(float $probability): bool
    {
        return $this->randomizer->nextFloat() < $probability;
    }

    /**
     * @param non-empty-list<array{int, int, int}> $ranges [weight, lowest, highest]
     * @return array{int, int} the lowest and highest of the range drawn by weight
     */
    public function pickRange(array $ranges): array
    {
        $draw = $this->randomizer->getInt(1, array_sum(array_column($ranges, 0)));
        foreach ($ranges as [$weight, $lowest, $highest]) {
            if ($draw <= $weight) {
                return [$lowest, $highest];
            }
            $draw -= $weight;
        }

        throw new \LogicException('The range weights do not add up.');
    }

    /** @param non-empty-list<array{int, int, int}> $ranges [weight, lowest, highest] */
    public function pickInRanges(array $ranges): int
    {
        [$lowest, $highest] = $this->pickRange($ranges);

        return $this->pickInt($lowest, $highest);
    }

    /**
     * @template T
     * @param non-empty-list<T> $values
     * @return T
     */
    public function pickFrom(array $values): mixed
    {
        return $values[$this->randomizer->getInt(0, \count($values) - 1)];
    }

    /**
     * @template T
     * @param list<T> $values
     * @return list<T> at most $count distinct positions of $values, in their original order
     */
    public function pickSome(array $values, int $count): array
    {
        if ($values === [] || $count <= 0) {
            return [];
        }
        if ($count >= \count($values)) {
            return $values;
        }

        return array_map(
            static fn (int $key): mixed => $values[$key],
            $this->randomizer->pickArrayKeys($values, $count),
        );
    }

    /**
     * @template T
     * @param list<T> $values
     * @return list<T>
     */
    public function shuffle(array $values): array
    {
        return $this->randomizer->shuffleArray($values);
    }
}
