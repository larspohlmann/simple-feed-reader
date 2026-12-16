<?php

declare(strict_types=1);

namespace App\Service\Foundation\Url\Support;

final class FragmentFreeUrl
{
    public static function stripFragment(string $url): string
    {
        return explode('#', $url, 2)[0];
    }

    private function __construct()
    {
    }
}
