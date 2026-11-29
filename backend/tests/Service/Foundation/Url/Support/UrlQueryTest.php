<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\Url\Support;

use App\Service\Foundation\Url\Support\UrlQuery;
use PHPUnit\Framework\TestCase;

final class UrlQueryTest extends TestCase
{
    public function testDecodesTheQueryParameters(): void
    {
        self::assertSame(
            ['from' => 'https://n.example/a?b=7', 'tag' => ['x', 'y']],
            UrlQuery::parseParameters('https://g.example/c?from=https%3A%2F%2Fn.example%2Fa%3Fb%3D7&tag[]=x&tag[]=y'),
        );
    }

    public function testAUrlWithoutAQueryHasNoParameters(): void
    {
        self::assertSame([], UrlQuery::parseParameters('https://news.example/a#from=b'));
    }
}
