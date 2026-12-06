<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class PlanFixtures
{
    public static function plan(string $name): StatementPlan
    {
        return (new PlanReader())->parsePlan(self::json($name), self::sql($name));
    }

    private static function json(string $name): string
    {
        return self::read($name . '.json');
    }

    private static function sql(string $name): string
    {
        return trim(self::read($name . '.sql'));
    }

    private static function read(string $file): string
    {
        $contents = file_get_contents(__DIR__ . '/Fixtures/' . $file);
        if ($contents === false) {
            throw new \RuntimeException('Missing plan fixture ' . $file);
        }

        return $contents;
    }
}
