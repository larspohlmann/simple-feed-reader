<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Service\Social\Social\Model\ThreadPostModel;
use App\Tests\Support\JsonMappers;
use PHPUnit\Framework\TestCase;

final class ThreadPostJsonTest extends TestCase
{
    public function testAnUndatedReplyHasNoPublishedTime(): void
    {
        $json = JsonMappers::threadPostJson()->from(new ThreadPostModel('https://x/1', null, '<p>one</p>', [], null));

        self::assertNull($json['publishedAt']);
        self::assertNull($json['linkCard']);
    }

    public function testAReplyKeepsItsWholeTextWithItsLineBreaks(): void
    {
        $words = trim(str_repeat('word ', 150));
        $reply = new ThreadPostModel('https://x/2', null, '<p>' . $words . '</p><p>Second.</p>', [], null);

        self::assertSame($words . "\nSecond.", JsonMappers::threadPostJson()->from($reply)['text']);
    }
}
