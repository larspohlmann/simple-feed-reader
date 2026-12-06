<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\SavedPosts;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\User;
use App\Repository\RetentionRepository;
use App\Service\Library\SavedPosts\SavedFeeds;
use App\Service\Library\SavedPosts\SavedPostDiscard;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\SavedPostFixtures;

final class SavedPostDiscardTest extends DbTestCase
{
    public function testAnUnprotectedSavedPostLeavesTheStoreAndTheSearchIndex(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $saved = SavedPostFixtures::entry($this->entityManager, $this->savedFeed(), 'gone', 'https://example.com/gone');
        $savedId = $saved->requireId();

        self::assertTrue($this->discardIndexingInto($writer)->deleteIfUnprotected($saved));

        self::assertSame([[$savedId]], $writer->forgets);
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Entry::class, $savedId));
    }

    public function testAnOrdinaryPostStaysAndTheIndexIsNotTold(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $feed = new Feed('https://example.com/ordinary.xml');
        $this->entityManager->persist($feed);
        $ordinary = SavedPostFixtures::entry($this->entityManager, $feed, 'stays', 'https://example.com/stays');

        self::assertFalse($this->discardIndexingInto($writer)->deleteIfUnprotected($ordinary));

        self::assertSame([], $writer->forgets);
    }

    private function savedFeed(): Feed
    {
        $user = new User('discard@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $savedFeeds = self::getContainer()->get(SavedFeeds::class);
        self::assertInstanceOf(SavedFeeds::class, $savedFeeds);

        return $savedFeeds->ensureSubscription($user, null)->getFeed();
    }

    private function discardIndexingInto(RecordingSearchIndexWriter $writer): SavedPostDiscard
    {
        $retention = self::getContainer()->get(RetentionRepository::class);
        self::assertInstanceOf(RetentionRepository::class, $retention);

        return new SavedPostDiscard($retention, EntryIndexers::with($writer));
    }
}
