<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\TrendingWindow;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\TrendingStoryEntryListRepository;
use App\Service\Outbound\Mail\Digest\DigestStoryEntryFinder;
use App\Service\Outbound\Mail\Digest\Model\DigestMatchesModel;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\TrendingFixtures;

final class DigestStoryEntryFinderTest extends DbTestCase
{
    private const string SINCE = '2031-05-14 10:00:00';

    private TrendingFixtures $fixtures;
    private DigestStoryEntryFinder $finder;
    private User $reader;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new TrendingFixtures($this->entityManager);
        $this->reader = $this->fixtures->reader('story-finder@example.com');
        $this->fixtures = $this->fixtures->ownedBy($this->reader);
        $this->feed = $this->fixtures->feed('story-finder');
        $this->finder = new DigestStoryEntryFinder(
            self::getContainer()->get(TrendingStoryEntryListRepository::class),
            self::getContainer()->get(EntryListRepository::class),
        );
    }

    public function testFindsWhatJoinedSinceTheLastMail(): void
    {
        $story = $this->storyJoinedAt(self::SINCE, $this->entry('At the last mail', '2031-05-14 09:00:00'));
        $this->fixtures->join($story, '2031-05-14 10:00:01', $this->entry('After', '2031-05-14 10:00:01'));

        $matches = $this->findFor($story);

        self::assertSame(['After'], self::titles($matches));
        self::assertSame(1, $matches->totalCount);
    }

    public function testCountsAnOldArticleThatJoinedLate(): void
    {
        $story = $this->storyJoinedAt('2031-05-14 09:00:00', $this->entry('First', '2031-05-14 09:00:00'));
        $this->fixtures->join($story, '2031-05-14 12:00:00', $this->entry('Old news', '2031-05-10 09:00:00'));

        self::assertSame(['Old news'], self::titles($this->findFor($story)));
    }

    public function testListsTheLatestJoinedFirst(): void
    {
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', $this->entry('Earlier join', '2031-05-14 11:00:00'));
        $this->fixtures->join($story, '2031-05-14 12:00:00', $this->entry('Later join', '2031-05-14 08:00:00'));

        $matches = $this->findFor($story);

        self::assertSame(2, $matches->totalCount);
        self::assertSame(['Later join', 'Earlier join'], self::titles($matches));
    }

    public function testListsArticlesThatJoinedTogetherNewestFirst(): void
    {
        $newest = $this->entry('Newest', '2031-05-14 10:50:00');
        $oldest = $this->entry('Oldest', '2031-05-14 10:10:00');
        $middle = $this->entry('Middle', '2031-05-14 10:30:00');
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', $newest, $oldest, $middle);

        self::assertSame(['Newest', 'Middle', 'Oldest'], self::titles($this->findFor($story)));
    }

    public function testListsArticlesOfOneMomentInAStableOrder(): void
    {
        $first = $this->entry('Stored first', '2031-05-14 10:30:00');
        $second = $this->entry('Stored second', '2031-05-14 10:30:00');
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', $first, $second);

        self::assertSame(['Stored second', 'Stored first'], self::titles($this->findFor($story)));
    }

    public function testCutsTheOldestOfTheArticlesThatJoinedTogether(): void
    {
        $newestFirst = array_map(
            fn (int $age): Entry => $this->entry('Entry ' . $age, \sprintf('2031-05-14 10:%02d:00', 59 - $age)),
            range(1, 12),
        );
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', ...$newestFirst);

        $matches = $this->findFor($story);

        self::assertSame(12, $matches->totalCount);
        self::assertSame(
            array_map(static fn (int $age): string => 'Entry ' . $age, range(1, 10)),
            self::titles($matches),
        );
    }

    public function testLeavesOutReadArticles(): void
    {
        $read = $this->entry('Read', '2031-05-14 11:00:00');
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', $read, $this->entry('Unread', '2031-05-14 11:30:00'));
        $state = new EntryState($this->reader, $read);
        $state->hide(new \DateTimeImmutable('2031-05-14 11:45:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $matches = $this->findFor($story);

        self::assertSame(['Unread'], self::titles($matches));
        self::assertSame(1, $matches->totalCount);
    }

    public function testCapsTheRowsButKeepsTheTotal(): void
    {
        $story = $this->storyJoinedAt('2031-05-14 09:00:00', $this->entry('Before', '2031-05-14 09:00:00'));
        for ($minute = 1; $minute <= 12; ++$minute) {
            $published = \sprintf('2031-05-14 08:%02d:00', 60 - $minute);
            $joined = \sprintf('2031-05-14 11:%02d:00', $minute);
            $this->fixtures->join($story, $joined, $this->entry('Entry ' . $minute, $published));
        }

        $matches = $this->findFor($story);

        self::assertSame(12, $matches->totalCount);
        self::assertSame(
            array_map(static fn (int $minute): string => 'Entry ' . $minute, range(12, 3)),
            self::titles($matches),
        );
    }

    public function testAStoryWithNothingNewHasNoKey(): void
    {
        $quiet = $this->storyJoinedAt('2031-05-14 09:00:00', $this->entry('Quiet', '2031-05-14 09:00:00'));
        $busy = $this->storyJoinedAt('2031-05-14 11:00:00', $this->entry('Busy', '2031-05-14 11:00:00'));

        $found = $this->finder->findJoinedSince(
            $this->reader->requireId(),
            [$quiet->requireId(), $busy->requireId()],
            new \DateTimeImmutable(self::SINCE),
        );

        self::assertSame([$busy->requireId()], array_keys($found));
    }

    public function testFindsTheNewsOfEveryStoryAskedFor(): void
    {
        $first = $this->storyJoinedAt('2031-05-14 11:00:00', $this->entry('First', '2031-05-14 11:00:00'));
        $second = $this->storyJoinedAt('2031-05-14 12:00:00', $this->entry('Second', '2031-05-14 12:00:00'));

        self::assertSame(['First'], self::titles($this->findFor($first, $second)));
        self::assertSame(['Second'], self::titles($this->findFor($second, $first)));
    }

    public function testAsksNothingForNoStories(): void
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $userId = $this->reader->requireId();
        $recorder->reset();

        self::assertSame([], $this->finder->findJoinedSince($userId, [], new \DateTimeImmutable(self::SINCE)));
        self::assertSame([], $recorder->queriesMatching('trending_story_entry'));
    }

    private function storyJoinedAt(string $joinedAt, Entry ...$members): TrendingStory
    {
        return $this->fixtures->story(TrendingWindow::Day, $joinedAt, ...$members);
    }

    private function entry(string $title, string $effectiveDate): Entry
    {
        return $this->fixtures->entry($this->feed, $title, $effectiveDate);
    }

    /** Asks for all the stories and answers with the first one's matches. */
    private function findFor(TrendingStory $story, TrendingStory ...$others): DigestMatchesModel
    {
        $found = $this->finder->findJoinedSince(
            $this->reader->requireId(),
            array_map(static fn (TrendingStory $asked): int => $asked->requireId(), [$story, ...array_values($others)]),
            new \DateTimeImmutable(self::SINCE),
        );
        self::assertArrayHasKey($story->requireId(), $found);

        return $found[$story->requireId()];
    }

    /** @return list<string> */
    private static function titles(DigestMatchesModel $matches): array
    {
        return array_map(static fn (EntryListRow $row): string => $row->entry->getTitle(), $matches->entries);
    }
}
