<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport\Support;

use App\Service\Library\EpubExport\Support\XmlText;
use PHPUnit\Framework\TestCase;

final class XmlTextTest extends TestCase
{
    public function testOnlyCharactersXmlAllowsRemain(): void
    {
        $allowed = "a\t\n\r \u{D7FF}\u{E000}\u{FFFD}\u{10000}\u{10FFFF}";

        self::assertSame($allowed, XmlText::clean($allowed));
        self::assertSame('ab', XmlText::clean("a\x00\x08\x0B\x0C\x0E\x1F\u{FFFE}\u{FFFF}b"));
    }

    public function testBrokenUtf8IsScrubbed(): void
    {
        self::assertSame('a?b', XmlText::clean("a\xC3b"));
        self::assertTrue(mb_check_encoding(XmlText::clean("\xED\xA0\x80"), 'UTF-8'));
    }
}
