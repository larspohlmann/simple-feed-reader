<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\LinkCard\Support;

use App\Entity\LinkCardContent;
use App\Service\Content\LinkCard\Support\ActivityPubLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivityPubLinkTest extends TestCase
{
    public function testTheFirstLinkAttachmentIsTheLinkedPage(): void
    {
        $object = ['type' => 'Page', 'attachment' => [['type' => 'Link', 'href' => 'https://github.com/a/b']]];

        self::assertSame('https://github.com/a/b', ActivityPubLink::parseLinkedUrl($object));
    }

    public function testANonLinkAttachmentIsSkipped(): void
    {
        $object = ['attachment' => [
            ['type' => 'Image', 'url' => 'https://i.example/1.png'],
            ['type' => 'Link', 'href' => 'https://b.example/2'],
        ]];

        self::assertSame('https://b.example/2', ActivityPubLink::parseLinkedUrl($object));
    }

    public function testAnUnusableLinkIsSkippedForTheNextOne(): void
    {
        $object = ['attachment' => [
            ['type' => 'Link', 'href' => '/relative'],
            ['type' => 'Link', 'href' => 'https://b.example/2'],
        ]];

        self::assertSame('https://b.example/2', ActivityPubLink::parseLinkedUrl($object));
    }

    public function testASingleAttachmentObjectCounts(): void
    {
        $object = ['attachment' => ['type' => 'Link', 'href' => 'https://b.example/2']];

        self::assertSame('https://b.example/2', ActivityPubLink::parseLinkedUrl($object));
    }

    public function testALinkAtTheLengthLimitIsKept(): void
    {
        $href = 'https://b.example/' . str_repeat('a', LinkCardContent::URL_MAX - \strlen('https://b.example/'));

        $object = ['attachment' => [['type' => 'Link', 'href' => $href]]];

        self::assertSame($href, ActivityPubLink::parseLinkedUrl($object));
    }

    public function testALinkBeyondTheLengthLimitIsNull(): void
    {
        $href = 'https://b.example/' . str_repeat('a', LinkCardContent::URL_MAX - \strlen('https://b.example/') + 1);

        $object = ['attachment' => [['type' => 'Link', 'href' => $href]]];

        self::assertNull(ActivityPubLink::parseLinkedUrl($object));
    }

    /** @param array<mixed> $object */
    #[DataProvider('objectsWithoutALink')]
    public function testNoUsableLinkIsNull(array $object): void
    {
        self::assertNull(ActivityPubLink::parseLinkedUrl($object));
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function objectsWithoutALink(): iterable
    {
        yield 'no attachment' => [['type' => 'Page']];
        yield 'attachment not an array' => [['attachment' => 'https://b.example/2']];
        yield 'relative href' => [['attachment' => [['type' => 'Link', 'href' => '/relative']]]];
        yield 'script href' => [['attachment' => [['type' => 'Link', 'href' => 'javascript:alert(1)']]]];
        yield 'href not a string' => [['attachment' => [['type' => 'Link', 'href' => ['https://b.example/2']]]]];
        yield 'no href' => [['attachment' => [['type' => 'Link']]]];
        yield 'document type' => [['attachment' => [['type' => 'Document', 'href' => 'https://b.example/2']]]];
        yield 'entry not an array' => [['attachment' => ['https://b.example/2']]];
    }
}
