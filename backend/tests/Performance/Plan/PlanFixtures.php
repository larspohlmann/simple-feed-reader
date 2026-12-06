<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class PlanFixtures
{
    public static function plan(string $name): StatementPlan
    {
        return (new PlanReader())->parsePlan(self::json($name), self::aliases($name));
    }

    public static function json(string $name): string
    {
        $contents = file_get_contents(__DIR__ . '/Fixtures/' . $name . '.json');
        if ($contents === false) {
            throw new \RuntimeException('Missing plan fixture ' . $name);
        }

        return $contents;
    }

    /** @return array<string, string> */
    public static function aliases(string $name): array
    {
        return match ($name) {
            'unread-per-subscription' => ['s0_' => 'subscription', 'e1_' => 'entry', 'e2_' => 'entry_state'],
            'entry-list-page' => ['e0_' => 'entry', 's1_' => 'subscription'],
            'delete-not-exists' => ['c0' => 'canonical_item', 'e0' => 'entry'],
            'in-subquery' => ['e0_' => 'entry', 's1_' => 'subscription'],
            'full-scan' => ['e0_' => 'entry'],
            default => [],
        };
    }
}
