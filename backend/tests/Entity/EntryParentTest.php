<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Entry;
use App\Entity\Feed;
use PHPUnit\Framework\TestCase;

final class EntryParentTest extends TestCase
{
    public function testANewEntryHasNoParent(): void
    {
        self::assertNull($this->buildEntry('root')->getParent());
    }

    public function testSetParentKeepsIt(): void
    {
        $root = $this->buildEntry('root');
        $reply = $this->buildEntry('reply');

        $reply->setParent($root);

        self::assertSame($root, $reply->getParent());
    }

    private function buildEntry(string $guid): Entry
    {
        $now = new \DateTimeImmutable('2026-12-04 10:00:00');
        $entry = new Entry(
            new Feed('https://example.com/feed.xml'),
            $guid,
            'https://m.example/' . $guid,
            'Title',
            $now,
            $now,
        );

        return $entry;
    }
}
