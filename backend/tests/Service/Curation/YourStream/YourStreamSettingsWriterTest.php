<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\YourStream;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\User;
use App\Entity\YourStreamState;
use App\Entity\YourStreamTuning;
use App\Enum\YourStreamPrecision;
use App\Repository\EntryMembershipSweepRepository;
use App\Repository\YourStreamSettingsRepository;
use App\Repository\YourStreamStateRepository;
use App\Service\Curation\YourStream\YourStreamSettingsWriter;
use App\Service\Library\Search\Membership\SettledCeiling;
use App\Tests\DbTestCase;
use Symfony\Component\Clock\MockClock;

final class YourStreamSettingsWriterTest extends DbTestCase
{
    private const int EARLIER_MARK = 0;

    private User $user;
    private Feed $feed;
    private YourStreamSettingsWriter $writer;
    private YourStreamStateRepository $states;
    private int $nextEntry = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = new User('writer@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);
        $this->feed = new Feed('https://example.com/feed.xml');
        $this->entityManager->persist($this->feed);
        $this->entityManager->flush();
        $streamSettings = self::getContainer()->get(YourStreamSettingsRepository::class);
        $states = self::getContainer()->get(YourStreamStateRepository::class);
        $entries = self::getContainer()->get(EntryMembershipSweepRepository::class);
        self::assertInstanceOf(YourStreamSettingsRepository::class, $streamSettings);
        self::assertInstanceOf(YourStreamStateRepository::class, $states);
        self::assertInstanceOf(EntryMembershipSweepRepository::class, $entries);
        $this->states = $states;
        $this->writer = new YourStreamSettingsWriter(
            $streamSettings,
            $states,
            new SettledCeiling($entries, new MockClock('2026-11-29 10:00:00')),
            $this->entityManager,
        );
    }

    public function testSwitchingOnMovesTheMarkToTheSettledCeiling(): void
    {
        $this->withState();
        $this->writer->save($this->user, $this->tuning(false));
        $settled = $this->entry('2026-11-29 09:00:00');
        $this->entry('2026-11-29 09:59:30');

        $this->writer->save($this->user, $this->tuning(true));

        self::assertSame($settled->requireId(), $this->readMark());
    }

    public function testChangingThePrecisionWhileOnLeavesTheMark(): void
    {
        $this->withState();
        $this->writer->save($this->user, $this->tuning(true));
        $this->entry('2026-11-29 09:00:00');

        $this->writer->save($this->user, new YourStreamTuning(true, YourStreamPrecision::Narrowest));

        self::assertSame(self::EARLIER_MARK, $this->readMark());
    }

    public function testSwitchingOffLeavesTheMark(): void
    {
        $this->withState();
        $this->writer->save($this->user, $this->tuning(true));
        $this->entry('2026-11-29 09:00:00');

        $this->writer->save($this->user, $this->tuning(false));

        self::assertSame(self::EARLIER_MARK, $this->readMark());
    }

    public function testChangingThePrecisionWhileOffLeavesTheMark(): void
    {
        $this->withState();
        $this->writer->save($this->user, $this->tuning(false));
        $this->entry('2026-11-29 09:00:00');

        $this->writer->save($this->user, new YourStreamTuning(false, YourStreamPrecision::Narrowest));

        self::assertSame(self::EARLIER_MARK, $this->readMark());
    }

    public function testTheFirstSaveLeavesTheMark(): void
    {
        $this->withState();
        $this->entry('2026-11-29 09:00:00');

        $this->writer->save($this->user, $this->tuning(true));

        self::assertSame(self::EARLIER_MARK, $this->readMark());
    }

    public function testSwitchingOnWithoutAStateCreatesNone(): void
    {
        $this->writer->save($this->user, $this->tuning(false));
        $this->entry('2026-11-29 09:00:00');

        $this->writer->save($this->user, $this->tuning(true));

        self::assertNull($this->states->findForUser($this->user));
    }

    private function tuning(bool $enabled): YourStreamTuning
    {
        return new YourStreamTuning($enabled, YourStreamPrecision::DEFAULT);
    }

    private function withState(): void
    {
        $this->entityManager->persist(new YourStreamState($this->user, self::EARLIER_MARK));
        $this->entityManager->flush();
    }

    private function readMark(): int
    {
        $this->entityManager->clear();

        return $this->states->findForUser($this->requireUser())?->matchedUpToEntryId() ?? -1;
    }

    private function requireUser(): User
    {
        $user = $this->entityManager->find(User::class, $this->user->requireId());
        self::assertNotNull($user);

        return $user;
    }

    private function entry(string $createdAt): Entry
    {
        $guid = 'writer-' . $this->nextEntry++;
        $entry = new Entry(
            $this->feed,
            $guid,
            'https://example.com/' . $guid,
            'Title ' . $guid,
            new \DateTimeImmutable($createdAt),
            new \DateTimeImmutable('2026-07-10T00:00:00Z'),
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }
}
