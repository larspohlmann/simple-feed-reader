<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Redis\Model;

use App\Service\Operations\Redis\Model\RedisChoice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedisChoiceTest extends TestCase
{
    /** @return iterable<string, array{string, RedisChoice}> */
    public static function environmentValues(): iterable
    {
        yield 'one' => ['1', RedisChoice::Enabled];
        yield 'zero' => ['0', RedisChoice::Declined];
        yield 'empty' => ['', RedisChoice::Undecided];
        yield 'padded one' => [' 1 ', RedisChoice::Enabled];
        yield 'word' => ['yes', RedisChoice::Undecided];
    }

    #[DataProvider('environmentValues')]
    public function testFromEnvironment(string $value, RedisChoice $expected): void
    {
        self::assertSame($expected, RedisChoice::fromEnvironment($value));
    }
}
