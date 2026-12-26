<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\DigestSource;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\TrendingWindow;
use App\Repository\TrendingStoryFollowRepository;
use App\Service\Curation\Trending\DigestSource\FollowedStoryDigestSource;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\TrendingFixtures;

final class FollowedStoryDigestSourceTest extends DbTestCase
{
    private const string SINCE = '2031-05-14 10:00:00';

    private TrendingFixtures $fixtures;
    private FollowedStoryDigestSource $source;
    private User $reader;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new TrendingFixtures($this->entityManager);
        $this->reader = $this->fixtures->reader('story-finder@example.com');
        $this->fixtures = $this->fixtures->ownedBy($this->reader);
        $this->feed = $this->fixtures->feed('story-finder');
        $this->source = self::getContainer()->get(FollowedStoryDigestSource::class);
    }

    public function testFindsWhatJoinedSinceTheLastMail(): void
    {
        $after = $this->entry('After', '2031-05-14 10:00:01');
        $story = $this->storyJoinedAt(self::SINCE, $this->entry('At the last mail', '2031-05-14 09:00:00'));
        $this->fixtures->join($story, '2031-05-14 10:00:01', $after);

        self::assertSame([$after->requireId()], $this->findEntryIds($story));
    }

    public function testCountsAnOldArticleThatJoinedLate(): void
    {
        $oldNews = $this->entry('Old news', '2031-05-10 09:00:00');
        $story = $this->storyJoinedAt('2031-05-14 09:00:00', $this->entry('First', '2031-05-14 09:00:00'));
        $this->fixtures->join($story, '2031-05-14 12:00:00', $oldNews);

        self::assertSame([$oldNews->requireId()], $this->findEntryIds($story));
    }

    public function testListsTheLatestJoinedFirst(): void
    {
        $earlierJoin = $this->entry('Earlier join', '2031-05-14 11:00:00');
        $laterJoin = $this->entry('Later join', '2031-05-14 08:00:00');
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', $earlierJoin);
        $this->fixtures->join($story, '2031-05-14 12:00:00', $laterJoin);

        self::assertSame(TrendingFixtures::entryIds([$laterJoin, $earlierJoin]), $this->findEntryIds($story));
    }

    public function testListsArticlesThatJoinedTogetherNewestFirst(): void
    {
        $newest = $this->entry('Newest', '2031-05-14 10:50:00');
        $oldest = $this->entry('Oldest', '2031-05-14 10:10:00');
        $middle = $this->entry('Middle', '2031-05-14 10:30:00');
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', $newest, $oldest, $middle);

        self::assertSame(TrendingFixtures::entryIds([$newest, $middle, $oldest]), $this->findEntryIds($story));
    }

    public function testListsArticlesOfOneMomentInAStableOrder(): void
    {
        $first = $this->entry('Stored first', '2031-05-14 10:30:00');
        $second = $this->entry('Stored second', '2031-05-14 10:30:00');
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', $first, $second);

        self::assertSame(TrendingFixtures::entryIds([$second, $first]), $this->findEntryIds($story));
    }

    public function testListsAllTheArticlesThatJoinedTogether(): void
    {
        $newestFirst = array_map(
            fn (int $age): Entry => $this->entry('Entry ' . $age, \sprintf('2031-05-14 10:%02d:00', 59 - $age)),
            range(1, 12),
        );
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', ...$newestFirst);

        self::assertSame(TrendingFixtures::entryIds($newestFirst), $this->findEntryIds($story));
    }

    public function testLeavesOutReadArticles(): void
    {
        $read = $this->entry('Read', '2031-05-14 11:00:00');
        $unread = $this->entry('Unread', '2031-05-14 11:30:00');
        $story = $this->storyJoinedAt('2031-05-14 11:00:00', $read, $unread);
        $state = new EntryState($this->reader, $read);
        $state->hide(new \DateTimeImmutable('2031-05-14 11:45:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        self::assertSame([$unread->requireId()], $this->findEntryIds($story));
    }

    public function testListsAllTheArticlesThatJoinedOneByOne(): void
    {
        $story = $this->storyJoinedAt('2031-05-14 09:00:00', $this->entry('Before', '2031-05-14 09:00:00'));
        $joined = [];
        for ($minute = 1; $minute <= 12; ++$minute) {
            $article = $this->entry('Entry ' . $minute, \sprintf('2031-05-14 08:%02d:00', 60 - $minute));
            $this->fixtures->join($story, \sprintf('2031-05-14 11:%02d:00', $minute), $article);
            $joined[] = $article;
        }

        self::assertSame(TrendingFixtures::entryIds(array_reverse($joined)), $this->findEntryIds($story));
    }

    public function testAStoryWithNothingNewGivesNoSection(): void
    {
        $this->storyJoinedAt('2031-05-14 09:00:00', $this->entry('Quiet', '2031-05-14 09:00:00'));
        $busy = $this->storyJoinedAt('2031-05-14 11:00:00', $this->entry('Busy', '2031-05-14 11:00:00'));

        self::assertSame([self::path($busy)], array_column($this->findSections(), 'morePath'));
    }

    public function testFindsTheNewsOfEveryStoryLatestJoinedFirst(): void
    {
        $first = $this->entry('First', '2031-05-14 11:00:00');
        $second = $this->entry('Second', '2031-05-14 12:00:00');
        $firstStory = $this->storyJoinedAt('2031-05-14 11:00:00', $first);
        $secondStory = $this->storyJoinedAt('2031-05-14 12:00:00', $second);

        self::assertEquals(
            [
                new DigestSectionModel(
                    'digest.part_followed_stories',
                    'Second',
                    self::path($secondStory),
                    [$second->requireId()],
                ),
                new DigestSectionModel(
                    'digest.part_followed_stories',
                    'First',
                    self::path($firstStory),
                    [$first->requireId()],
                ),
            ],
            $this->findSections(),
        );
    }

    public function testAHeadlineIsOneLine(): void
    {
        $this->storyJoinedAt('2031-05-14 11:00:00', $this->entry("Alpha\r\nleads\tagain", '2031-05-14 11:00:00'));

        self::assertSame(['Alpha leads again'], array_column($this->findSections(), 'title'));
    }

    public function testAsksNoMembersWithoutAnIncludedStory(): void
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $userId = $this->reader->requireId();
        $recorder->reset();

        self::assertSame([], $this->source->findSections($userId, new \DateTimeImmutable(self::SINCE)));
        self::assertCount(1, $recorder->queries());
    }

    private function storyJoinedAt(string $joinedAt, Entry ...$members): TrendingStory
    {
        $story = $this->fixtures->story(TrendingWindow::Day, $joinedAt, ...$members);
        $this->fixtures->follow($this->reader, $story, $joinedAt);
        self::getContainer()->get(TrendingStoryFollowRepository::class)
            ->changeDigestInclusion($this->reader->requireId(), $story->requireId(), true);

        return $story;
    }

    private function entry(string $title, string $effectiveDate): Entry
    {
        return $this->fixtures->entry($this->feed, $title, $effectiveDate);
    }

    /** @return list<DigestSectionModel> */
    private function findSections(): array
    {
        return $this->source->findSections($this->reader->requireId(), new \DateTimeImmutable(self::SINCE));
    }

    /** @return list<int> what the story's section, the only one, lists */
    private function findEntryIds(TrendingStory $story): array
    {
        $sections = $this->findSections();
        self::assertSame([self::path($story)], array_column($sections, 'morePath'));

        return $sections[0]->entryIds;
    }

    private static function path(TrendingStory $story): string
    {
        return 'trending/stories/' . $story->requireId();
    }
}
