<?php

declare(strict_types=1);

namespace App\Tests\Dto\Me;

use App\Dto\Me\CheckDigestImageAddressRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckDigestImageAddressRequestTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string}> */
    public static function addresses(): iterable
    {
        yield 'none' => [null, null];
        yield 'empty' => ['', null];
        yield 'trailing slashes' => ['https://images.example.com/reader//', 'https://images.example.com/reader'];
    }

    #[DataProvider('addresses')]
    public function testTheAddressIsNormalisedAsASavedOneIs(?string $entered, ?string $expected): void
    {
        self::assertSame($expected, new CheckDigestImageAddressRequest($entered)->toImageBaseUrl());
    }
}
