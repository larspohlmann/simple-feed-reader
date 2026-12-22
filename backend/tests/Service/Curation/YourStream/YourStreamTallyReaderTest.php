<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\YourStream;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Entity\YourStreamState;
use App\Entity\YourStreamTuning;
use App\Entity\YourStreamWord;
use App\Enum\FeedLanguage;
use App\Enum\YourStreamPrecision;
use App\Service\Curation\YourStream\YourStreamTallyReader;
use App\Tests\DbTestCase;
use App\Tests\Support\RecordsQueries;
use App\Tests\Support\StoresYourStreamTuning;

final class YourStreamTallyReaderTest extends DbTestCase
{
    use RecordsQueries;
    use StoresYourStreamTuning;

    public function testADisabledStreamIsUnavailable(): void
    {
        [$user, $feed] = $this->streamReader('stream-tally-off@example.com');
        $this->streamWord($user, 'solar');
        $this->streamWord($user, 'wind');
        $this->streamMember($user, $this->entry($feed, 'off-member'));
        $this->entityManager->flush();
        $this->storeYourStreamTuning($user, new YourStreamTuning(false, YourStreamPrecision::DEFAULT));
        $reader = $this->reader();
        $this->startRecordingQueries();

        $stream = $reader->readTally($user->requireId());

        self::assertFalse($stream->available);
        self::assertSame(0, $stream->unreadCount);
        self::assertSame(0, $stream->entryCount);
        self::assertSame([], $this->recordedQueriesMatching('/your_stream_entry/'));
    }

    public function testAnEnabledStreamWithoutWordsOrMembersIsUnavailable(): void
    {
        [$user] = $this->streamReader('stream-tally-empty@example.com');
        $this->entityManager->flush();

        self::assertFalse($this->reader()->readTally($user->requireId())->available);
    }

    public function testAnEnabledStreamWithoutWordsButWithMembersStaysAvailable(): void
    {
        [$user, $feed] = $this->streamReader('stream-tally-members@example.com');
        $this->streamMember($user, $this->entry($feed, 'kept-member'));
        $this->entityManager->flush();

        $stream = $this->reader()->readTally($user->requireId());

        self::assertTrue($stream->available);
        self::assertSame(1, $stream->unreadCount);
        self::assertSame(1, $stream->entryCount);
    }

    public function testAnEnabledStreamWithWordsAndNoMembersIsAvailable(): void
    {
        [$user] = $this->streamReader('stream-tally-words@example.com');
        $this->streamWord($user, 'solar');
        $this->entityManager->flush();

        $stream = $this->reader()->readTally($user->requireId());

        self::assertTrue($stream->available);
        self::assertSame(0, $stream->entryCount);
    }

    public function testTheStreamCountsItsUnreadAndAllMatches(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('stream-tally@example.com', $when);
        $this->entityManager->persist($user);
        $feed = new Feed('https://example.com/stream-matches.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, $when));
        $this->entityManager->persist(new YourStreamState($user, 0));
        $read = $this->entry($feed, 'read-member');
        $this->streamMember($user, $read);
        $this->streamMember($user, $this->entry($feed, 'unread-member'));
        $this->entry($feed, 'not-a-member');
        $state = new EntryState($user, $read);
        $state->hide($when);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $stream = $this->reader()->readTally($user->requireId());

        self::assertTrue($stream->available);
        self::assertSame(1, $stream->unreadCount);
        self::assertSame(2, $stream->entryCount);
    }

    public function testAFeedSwitchedOutOfYourStreamLeavesTheCounts(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('stream-tally-out@example.com', $when);
        $this->entityManager->persist($user);
        $feed = new Feed('https://example.com/stream-out.xml');
        $this->entityManager->persist($feed);
        $subscription = new Subscription($user, $feed, $when);
        $subscription->changeInclusions(new InclusionChange(yourStream: false));
        $this->entityManager->persist($subscription);
        $this->entityManager->persist(new YourStreamState($user, 0));
        $this->streamWord($user, 'solar');
        $this->streamMember($user, $this->entry($feed, 'hidden-member'));
        $this->entityManager->flush();

        $stream = $this->reader()->readTally($user->requireId());

        self::assertTrue($stream->available);
        self::assertSame(0, $stream->unreadCount);
        self::assertSame(0, $stream->entryCount);
    }

    /** @return array{User, Feed} */
    private function streamReader(string $email): array
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User($email, $when);
        $this->entityManager->persist($user);
        $feed = new Feed('https://example.com/' . $email . '.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, $when));
        $this->entityManager->persist(new YourStreamState($user, 0));

        return [$user, $feed];
    }

    private function streamWord(User $user, string $stem): void
    {
        $this->entityManager->persist(new YourStreamWord($user, FeedLanguage::English, $stem, $stem, 1.0, 1.0));
    }

    private function reader(): YourStreamTallyReader
    {
        $reader = self::getContainer()->get(YourStreamTallyReader::class);
        self::assertInstanceOf(YourStreamTallyReader::class, $reader);

        return $reader;
    }

    private function streamMember(User $user, Entry $entry): void
    {
        $this->entityManager->persist(
            new YourStreamEntry($user, $entry, new \DateTimeImmutable('2026-11-27 12:00:00'), 1.0, 'stem'),
        );
    }

    private function entry(Feed $feed, string $guid): Entry
    {
        $createdAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry($feed, $guid, null, $guid, $createdAt, $createdAt);
        $this->entityManager->persist($entry);

        return $entry;
    }
}
