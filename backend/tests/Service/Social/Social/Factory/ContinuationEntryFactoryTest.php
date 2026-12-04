<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Social\Factory;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryMedium;
use App\Entity\Feed;
use App\Service\Content\Comments\Model\CommentAuthorModel;
use App\Service\Content\Comments\Model\CommentEmbedsModel;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Social\Social\Factory\ContinuationEntryFactory;
use App\Tests\Support\EntryUrlHashes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ContinuationEntryFactoryTest extends TestCase
{
    private const string REPLY = 'https://mastodon.example/@a/2';

    public function testAContinuationIsTheReplyUnderItsParentInTheParentsFeedByItsAuthor(): void
    {
        $parent = self::parent();
        $medium = new EntryMedium('https://cdn.example/a.jpg', 'image', 640, 480, null, 'A photo');

        $continuation = self::factory()->build($parent, self::reply(
            new \DateTimeImmutable('2026-10-17T10:15:31+02:00'),
            new CommentEmbedsModel([$medium]),
        ));

        self::assertSame($parent, $continuation->getParent());
        self::assertSame($parent->getFeed(), $continuation->getFeed());
        self::assertEquals($parent->getAuthor(), $continuation->getAuthor());
        self::assertSame(self::REPLY, $continuation->getGuid());
        self::assertSame(self::REPLY, $continuation->getUrl());
        self::assertSame(
            EntryUrlHashes::production()->hashEntryUrl(self::REPLY, self::REPLY),
            $continuation->getLocation()->getUrlHash(),
        );
        self::assertSame('', $continuation->getTitle());
        self::assertSame('<p>more</p>', $continuation->getText()->getContentHtml());
        self::assertEquals([$medium], $continuation->getMedia());
    }

    public function testItsDatesAreTheReplysInUtcAndItWasCreatedNow(): void
    {
        $continuation = self::factory()->build(
            self::parent(),
            self::reply(new \DateTimeImmutable('2026-10-17T10:15:31+02:00')),
        );

        self::assertSame('2026-10-17 08:15:31 UTC', $continuation->getPublishedAt()?->format('Y-m-d H:i:s e'));
        self::assertSame('2026-10-17 08:15:31 UTC', $continuation->getEffectiveDate()->format('Y-m-d H:i:s e'));
        self::assertSame('2026-10-18 12:00:00', $continuation->getCreatedAt()->format('Y-m-d H:i:s'));
    }

    public function testAnUndatedReplyTakesNowAsItsEffectiveDate(): void
    {
        $continuation = self::factory()->build(self::parent(), self::reply(null));

        self::assertNull($continuation->getPublishedAt());
        self::assertSame('2026-10-18 12:00:00', $continuation->getEffectiveDate()->format('Y-m-d H:i:s'));
    }

    public function testAReplyWithoutAnAddressIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::factory()->build(self::parent(), new EntryCommentModel(
            new CommentAuthorModel('A', null, null, null),
            null,
            null,
            '<p>more</p>',
            true,
        ));
    }

    private static function factory(): ContinuationEntryFactory
    {
        return new ContinuationEntryFactory(
            new NaiveUtcClock(new MockClock('2026-10-18 14:00:00', 'Europe/Berlin')),
            EntryUrlHashes::production(),
        );
    }

    private static function parent(): Entry
    {
        $at = new \DateTimeImmutable('2026-10-17 08:00:00');
        $parent = new Entry(new Feed('https://mastodon.example/@a.rss'), 'root', 'root', 'Root', $at, $at);
        $parent->setAuthor(new EntryAuthor('A', 'https://mastodon.example/@a', 'https://cdn.example/a.png'));

        return $parent;
    }

    private static function reply(
        ?\DateTimeImmutable $publishedAt,
        CommentEmbedsModel $embeds = new CommentEmbedsModel(),
    ): EntryCommentModel {
        return new EntryCommentModel(
            new CommentAuthorModel('A', null, null, null),
            self::REPLY,
            $publishedAt,
            '<p>more</p>',
            true,
            $embeds,
        );
    }
}
