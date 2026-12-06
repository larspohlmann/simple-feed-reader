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
