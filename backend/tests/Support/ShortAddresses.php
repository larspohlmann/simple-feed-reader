<?php

declare(strict_types=1);

namespace App\Tests\Support;

final class ShortAddresses
{
    /** @return iterable<string, array{string, bool}> */
    public static function provideAddresses(): iterable
    {
        yield 'a Short' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ', true];
        yield 'a regular video' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', false];
        yield 'an article' => ['https://example.com/shorts/dQw4w9WgXcQ', false];
    }

    private function __construct()
    {
    }
}
