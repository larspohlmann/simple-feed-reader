<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\LinkCard\FeatureUse;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\ShareEnrichment;
use App\Enum\PlannedTask;
use App\Enum\ShareEnrichmentKind;
use App\Repository\ShareEnrichmentRepository;
use App\Service\Content\LinkCard\FeatureUse\LinkCardsInUse;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\DbTestCase;

final class LinkCardsInUseTest extends DbTestCase
{
    public function testNamesTheLinkCardsTask(): void
    {
        self::assertSame([PlannedTask::LinkCards], $this->check()->plannedTasks());
    }

    public function testLinkCardsAreNotInUseWithoutAQueuedRow(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testLinkCardsAreNotInUseForAnAppViewRow(): void
    {
        $this->queue(ShareEnrichmentKind::AppView);

        self::assertFalse($this->check()->isInUse());
    }

    public function testLinkCardsAreInUseForAQueuedLinkCardRow(): void
    {
        $this->queue(ShareEnrichmentKind::LinkCards);

        self::assertTrue($this->check()->isInUse());
    }

    private function queue(ShareEnrichmentKind $kind): void
    {
        $feed = new Feed('https://mastodon.test/@a.rss');
        $queuedAt = new \DateTimeImmutable('-1 hour');
        $entry = new Entry($feed, 'https://mastodon.test/@a/1', null, 'Post', $queuedAt, $queuedAt);
        $this->entityManager->persist($feed);
        $this->entityManager->persist($entry);
        $this->entityManager->persist(new ShareEnrichment($entry, $kind, $queuedAt));
        $this->entityManager->flush();
    }

    private function check(): LinkCardsInUse
    {
        $enrichments = self::getContainer()->get(ShareEnrichmentRepository::class);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(ShareEnrichmentRepository::class, $enrichments);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new LinkCardsInUse($enrichments, $clock);
    }
}
