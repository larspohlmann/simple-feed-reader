<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\User;
use App\Enum\TrendingWindow;
use App\Repository\TrendingStoryEntryListRepository;
use App\Service\Curation\Trending\TrendingStoryUnread;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\Clock\MockClock;

final class TrendingStoryUnreadTest extends DbTestCase
{
    private TrendingFixtures $fixtures;
    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = new User('trending-unread@example.com', new \DateTimeImmutable('2031-01-01 00:00:00'));
        $this->entityManager->persist($this->reader);
        $this->entityManager->flush();
        $this->fixtures = (new TrendingFixtures($this->entityManager))->ownedBy($this->reader);
    }

    public function testAShownStoryNamesTheMembersTheReaderHasNotRead(): void
    {
        $alpha = $this->fixtures->feed('alpha');
        $beta = $this->fixtures->feed('beta');
        $gamma = $this->fixtures->feed('gamma');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma);
        $read = $this->fixtures->entry($alpha, 'Alpha', '2031-05-14 08:00:00');
        $betaEntry = $this->fixtures->entry($beta, 'Beta', '2031-05-14 09:00:00');
        $gammaEntry = $this->fixtures->entry($gamma, 'Gamma', '2031-05-14 09:30:00');
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $read, $betaEntry, $gammaEntry);
        $this->markRead($this->reader, $read);

        self::assertSame(
            [$story->requireId() => [$betaEntry->requireId(), $gammaEntry->requireId()]],
            $this->unread()->forReader($this->reader->requireId(), TrendingWindow::Day),
        );
    }

    public function testAShownStoryWithEverythingReadNamesNone(): void
    {
        $alpha = $this->fixtures->feed('alpha');
        $beta = $this->fixtures->feed('beta');
        $gamma = $this->fixtures->feed('gamma');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma);
        $members = [
            $this->fixtures->entry($alpha, 'Alpha', '2031-05-14 08:00:00'),
            $this->fixtures->entry($beta, 'Beta', '2031-05-14 09:00:00'),
            $this->fixtures->entry($gamma, 'Gamma', '2031-05-14 09:30:00'),
        ];
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', ...$members);
        foreach ($members as $member) {
            $this->markRead($this->reader, $member);
        }

        self::assertSame(
            [$story->requireId() => []],
            $this->unread()->forReader($this->reader->requireId(), TrendingWindow::Day),
        );
    }

    public function testEveryShownStoryNamesItsOwnUnreadMembers(): void
    {
        $alpha = $this->fixtures->feed('alpha');
        $beta = $this->fixtures->feed('beta');
        $gamma = $this->fixtures->feed('gamma');
        $this->fixtures->subscribe($this->reader, $alpha, $beta, $gamma);
        $harbour = [
            $this->fixtures->entry($alpha, 'Harbour alpha', '2031-05-14 08:00:00'),
            $this->fixtures->entry($beta, 'Harbour beta', '2031-05-14 08:10:00'),
            $this->fixtures->entry($gamma, 'Harbour gamma', '2031-05-14 08:20:00'),
        ];
        $budget = [
            $this->fixtures->entry($alpha, 'Budget alpha', '2031-05-14 09:00:00'),
            $this->fixtures->entry($beta, 'Budget beta', '2031-05-14 09:10:00'),
            $this->fixtures->entry($gamma, 'Budget gamma', '2031-05-14 09:20:00'),
        ];
        $harbourStory = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', ...$harbour);
        $budgetStory = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', ...$budget);

        $unread = $this->unread()->forReader($this->reader->requireId(), TrendingWindow::Day);

        self::assertEqualsCanonicalizing(
            [$harbourStory->requireId(), $budgetStory->requireId()],
            array_keys($unread),
        );
        self::assertSame(self::idsOf($budget), $unread[$budgetStory->requireId()]);
    }

    public function testAWindowThatShowsNoStoryNamesNone(): void
    {
        self::assertSame([], $this->unread()->forReader($this->reader->requireId(), TrendingWindow::Week));
    }

    private function unread(): TrendingStoryUnread
    {
        $storyEntries = self::getContainer()->get(TrendingStoryEntryListRepository::class);
        self::assertInstanceOf(TrendingStoryEntryListRepository::class, $storyEntries);

        return new TrendingStoryUnread(
            TrendingWiring::readerWindows($this->entityManager, new MockClock('2031-05-14 12:00:00', 'UTC')),
            $storyEntries,
        );
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private static function idsOf(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
    }

    private function markRead(User $user, Entry $entry): void
    {
        $state = new EntryState($user, $entry);
        $state->hide(new \DateTimeImmutable('2031-05-14 11:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }
}
