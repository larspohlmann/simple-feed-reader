<?php

declare(strict_types=1);

namespace App\Http;

final class TrendingCountJson
{
    /** @return array{stories: int} */
    public static function from(int $stories): array
    {
        return ['stories' => $stories];
    }
}
