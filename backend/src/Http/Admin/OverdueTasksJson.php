<?php

declare(strict_types=1);

namespace App\Http\Admin;

final class OverdueTasksJson
{
    /** @return array{overdue: int} */
    public static function from(int $overdue): array
    {
        return ['overdue' => $overdue];
    }
}
