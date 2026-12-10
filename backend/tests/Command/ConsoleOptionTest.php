<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ConsoleOption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConsoleOptionTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string}> */
    public static function texts(): iterable
    {
        yield 'absent' => [null, null];
        yield 'empty' => ['', null];
        yield 'blank' => ['   ', null];
        yield 'padded' => ['  var/out.jsonl ', 'var/out.jsonl'];
    }

    #[DataProvider('texts')]
    public function testParseTextTrimsAndReadsBlankAsAbsent(?string $given, ?string $read): void
    {
        self::assertSame($read, ConsoleOption::parseText($given));
    }
}
