<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EntryList;

use App\Entity\Entry;
use App\Entity\User;
use App\Enum\TrendingWindow;
use App\Repository\EntryListRowStory;
use App\Service\Library\EntryList\EntryStories;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;

final class EntryStoriesTest extends DbTestCase
{
    private const string OLDER = '2031-05-14 08:00:00';
    private const string NEWER = '2031-05-14 09:00:00';

    private User $reader;
    private TrendingFixtures $fixtures;
    private EntryStories $stories;

    protected function setUp(): void
    {
        parent::setUp();
        $fixtures = new TrendingFixtures($this->entityManager);
        $this->reader = $fixtures->reader('entry-stories@example.com');
        $this->fixtures = $fixtures->ownedBy($this->reader);
        $this->stories = self::getContainer()->get(EntryStories::class);
    }

    public function testANewerStoryOfOneEntryGivesWayToAnOlderOneOfThree(): void
    {
        $entry = $this->persistEntry('alpha');
        $older = $this->fixtures->story(
            TrendingWindow::Day,
            self::OLDER,
            $entry,
            $this->persistEntry('beta'),
            $this->persistEntry('gamma'),
        );
        $this->fixtures->story(TrendingWindow::Week, self::NEWER, $entry);

        self::assertEquals(
            [$entry->requireId() => new EntryListRowStory($older->requireId(), 3)],
            $this->findStories($entry),
        );
    }

    public function testAStoryHoldingOnlyTheEntryAndItsCopyIsNone(): void
    {
        $url = 'https://news.example/article';
        $entry = $this->fixtures->article($this->fixtures->feed('alpha'), 'Article', self::OLDER, $url);
        $copy = $this->fixtures->article($this->fixtures->feed('beta'), 'Copy', self::OLDER, $url);
        $this->fixtures->story(TrendingWindow::Day, self::NEWER, $entry, $copy);

        self::assertSame([], $this->findStories($entry));
    }

    public function testAHiddenStoryStillCounts(): void
    {
        $entry = $this->persistEntry('alpha');
        $story = $this->fixtures->story(TrendingWindow::Day, self::NEWER, $entry, $this->persistEntry('beta'));
        $this->fixtures->hide($this->reader, $story);

        self::assertEquals(
            [$entry->requireId() => new EntryListRowStory($story->requireId(), 2)],
            $this->findStories($entry),
        );
    }

    public function testTheNewerOfTwoStoriesOfTwoIsPicked(): void
    {
        $entry = $this->persistEntry('alpha');
        $other = $this->persistEntry('beta');
        $newer = $this->fixtures->story(TrendingWindow::Day, self::NEWER, $entry, $other);
        $this->fixtures->story(TrendingWindow::Week, self::OLDER, $entry, $other);

        self::assertEquals(
            [$entry->requireId() => new EntryListRowStory($newer->requireId(), 2)],
            $this->findStories($entry),
        );
    }

    /** @return array<int, EntryListRowStory> */
    private function findStories(Entry $entry): array
    {
        return $this->stories->findByEntry($this->reader->requireId(), [$entry->requireId()]);
    }

    private function persistEntry(string $feedName): Entry
    {
        return $this->fixtures->entry($this->fixtures->feed($feedName), 'Entry of ' . $feedName, self::OLDER);
    }
}
