<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Repository\PendingImageVerificationRepository;
use App\Service\Operations\Queue\Model\QueueName;
use App\Tests\DbTestCase;

final class PendingImageVerificationTest extends DbTestCase
{
    public function testReturnsOnlyEntriesWithAPendingImage(): void
    {
        $feed = $this->feed();
        $pending = $this->entry($feed, 'pending');
        $pending->getImage()->storePending('https://i/pending.jpg', null, null);
        $verified = $this->entry($feed, 'verified');
        $verified->getImage()->storePending('https://i/verified.jpg', null, null);
        $verified->getImage()->recordMeasurement(800, 600, new \DateTimeImmutable('2026-09-21 10:00:00'));
        $this->entry($feed, 'no-image');
        $this->entityManager->flush();

        $found = $this->repository()->findPendingImageVerification(50);

        $guids = array_map(static fn (Entry $entry): string => $entry->getGuid(), $found);
        self::assertContains('pending', $guids);
        self::assertNotContains('verified', $guids);
        self::assertNotContains('no-image', $guids);
    }

    public function testHonoursTheLimit(): void
    {
        $feed = $this->feed();
        foreach (['a', 'b', 'c'] as $guid) {
            $this->entry($feed, $guid)->getImage()->storePending('https://i/' . $guid . '.jpg', null, null);
        }
        $this->entityManager->flush();

        self::assertCount(2, $this->repository()->findPendingImageVerification(2));
    }

    public function testSkipsAnUnjudgedImageThatWasNeverQueued(): void
    {
        $feed = $this->feed();
        $this->entry($feed, 'restored');
        $pending = $this->entry($feed, 'pending-sibling');
        $pending->getImage()->storePending('https://i/pending-sibling.jpg', null, null);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry SET image_url = ? WHERE guid = ?',
            ['https://i/restored.jpg', 'restored'],
        );
        $this->entityManager->clear();

        $found = $this->repository()->findPendingImageVerification(50);

        $guids = array_map(static fn (Entry $entry): string => $entry->getGuid(), $found);
        self::assertNotContains('restored', $guids);
        self::assertContains('pending-sibling', $guids);
    }

    public function testReturnsFreshImagesBeforeRetriedOnes(): void
    {
        $feed = $this->feed();
        $retried = $this->entry($feed, 'retried');
        $retried->getImage()->storePending('https://i/retried.jpg', null, null);
        $retried->getImage()->recordFailedProbe();
        $fresh = $this->entry($feed, 'fresh');
        $fresh->getImage()->storePending('https://i/fresh.jpg', null, null);
        $this->entityManager->flush();

        $found = $this->repository()->findPendingImageVerification(50);

        $guids = array_map(static fn (Entry $entry): string => $entry->getGuid(), $found);
        self::assertSame(['fresh', 'retried'], $guids);
    }

    public function testTheBacklogCountsPendingImagesAndDatesThemByTheirEntry(): void
    {
        $feed = $this->feed();
        $this->entry($feed, 'pending')->getImage()->storePending('https://i/pending.jpg', null, null);
        $verified = $this->entry($feed, 'verified');
        $verified->getImage()->storePending('https://i/verified.jpg', null, null);
        $verified->getImage()->recordMeasurement(800, 600, new \DateTimeImmutable('2026-09-21 10:00:00'));
        $this->entityManager->flush();

        $backlog = $this->repository()->findBacklog(QueueName::ImageVerification);

        self::assertSame(1, $backlog->waiting);
        self::assertSame('2026-09-21 06:00:00', $backlog->oldestQueuedAt?->format('Y-m-d H:i:s'));
    }

    private function feed(): Feed
    {
        $feed = new Feed('https://example.test/feed.xml');
        $this->entityManager->persist($feed);

        return $feed;
    }

    private function entry(Feed $feed, string $guid): Entry
    {
        $entry = new Entry(
            $feed,
            $guid,
            'https://example.test/' . $guid,
            'Title ' . $guid,
            new \DateTimeImmutable('2026-09-21 06:00:00'),
            new \DateTimeImmutable('2026-09-21 05:00:00'),
        );
        $this->entityManager->persist($entry);

        return $entry;
    }

    private function repository(): PendingImageVerificationRepository
    {
        $repository = self::getContainer()->get(PendingImageVerificationRepository::class);
        self::assertInstanceOf(PendingImageVerificationRepository::class, $repository);

        return $repository;
    }
}
