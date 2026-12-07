<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Share\Support;

use App\Service\Social\Share\Support\ShareAttribution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShareAttributionTest extends TestCase
{
    #[DataProvider('sharers')]
    public function testNamesTheSharerAndLinksOnlyAWebPage(?string $name, ?string $profileUrl, string $expected): void
    {
        self::assertSame($expected, ShareAttribution::boost($name, $profileUrl));
    }

    /** @return iterable<string, array{?string, ?string, string}> */
    public static function sharers(): iterable
    {
        yield 'name and page' => [
            'Carol <3',
            'https://mastodon.example/@carol',
            '<p>Boosted by <a href="https://mastodon.example/@carol">Carol &lt;3</a></p>',
        ];
        yield 'name only' => ['Carol <3', null, '<p>Boosted by Carol &lt;3</p>'];
        yield 'no name' => [null, 'https://mastodon.example/@carol', ''];
    }

    public function testARepostReadsRepostedBy(): void
    {
        self::assertSame('<p>Reposted by Carol</p>', ShareAttribution::repost('Carol', null));
    }

    #[DataProvider('lines')]
    public function testRecognisesOnlyItsOwnLine(string $line, bool $expected): void
    {
        self::assertSame($expected, ShareAttribution::isLine($line));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function lines(): iterable
    {
        yield 'boost' => ['Boosted by @carol@mastodon.example', true];
        yield 'repost' => ['Reposted by Carol <3', true];
        yield 'lead alone' => ['Boosted by', false];
        yield 'lead inside a sentence' => ['It was boosted by Carol', false];
        yield 'another lead' => ['Shared by Carol', false];
    }
}
