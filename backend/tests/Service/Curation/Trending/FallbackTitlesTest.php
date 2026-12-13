<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Entity\Entry;
use App\Enum\FeedLanguage;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\StoredStoryModel;
use App\Service\Curation\Trending\Model\StoryAssignmentModel;
use App\Service\Curation\Trending\Model\StoryMatchModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Curation\Trending\StoryMatching;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\Clock\MockClock;

final class FallbackTitlesTest extends DbTestCase
{
    private const string TICKER_ONLY = '+++';

    private const string CENTRED_HEADLINE = 'Hafenstreik legt Hamburg lahm';

    private const array LATER_HEADLINES = ['Hafenstreik in Hamburg: Terminals lahm', 'Streik legt Hamburg lahm'];

    private const array AGED_OUT_TIMES = ['2031-05-13 08:00:00', '2031-05-13 20:00:00', '2031-05-13 21:00:00'];

    private TrendingFixtures $fixtures;

    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new TrendingFixtures($this->entityManager);
        $this->clock = new MockClock('2031-05-14 12:00:00', 'UTC');
    }

    public function testAHeadlineOfOnlyTickerMarksIsNoCandidate(): void
    {
        $entries = $this->portStrike();

        $titles = $this->fallbackTitlesOfTheStory([$entries[0]]);

        self::assertSame(['Streik legt Hamburg lahm'], $titles);
    }

    public function testAStoryWhoseHeadlinesAreAllTickerMarksTakesNoFallback(): void
    {
        self::assertSame([], $this->fallbackTitlesOfTheStory($this->portStrike()));
    }

    public function testAnUnchangedTitledStoryKeepsItsFallbackWhateverTheMemberOrder(): void
    {
        $entries = $this->portStrike();
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);

        $titles = $this->fallbackTitlesOfTheStory([], [new StoredStoryModel(1, array_reverse($ids), $ids[1], true)]);

        self::assertSame([], $titles);
    }

    public function testAStoryWithoutARecordedFallbackEntryIsTitledAgain(): void
    {
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $this->portStrike());

        $titles = $this->fallbackTitlesOfTheStory([], [new StoredStoryModel(1, $ids, null, true)]);

        self::assertCount(1, $titles);
    }

    public function testAStoryWhoseFallbackEntryLeftIsTitledAgain(): void
    {
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $this->portStrike());

        $titles = $this->fallbackTitlesOfTheStory([], [new StoredStoryModel(1, $ids, 99_999_999, true)]);

        self::assertCount(1, $titles);
    }

    public function testAStoryThatNeverHadATitleIsTitledAgain(): void
    {
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $this->portStrike());

        $titles = $this->fallbackTitlesOfTheStory([], [new StoredStoryModel(1, $ids, $ids[1], false)]);

        self::assertCount(1, $titles);
    }

    public function testAnOutletHeadlineOlderThanTwelveHoursBeforeTheNewestMemberIsNoCandidate(): void
    {
        $this->portStrike(self::AGED_OUT_TIMES);

        $titles = $this->fallbackTitlesOfTheStory([]);

        self::assertCount(1, $titles);
        self::assertContains($titles[0], self::LATER_HEADLINES);
    }

    public function testTheCentredHeadlineWinsWhileItIsRecent(): void
    {
        $this->portStrike(['2031-05-13 10:00:00', '2031-05-13 20:00:00', '2031-05-13 21:00:00']);

        self::assertSame([self::CENTRED_HEADLINE], $this->fallbackTitlesOfTheStory([]));
    }

    public function testATitledStoryWhoseTitleEntryAgedOutIsTitledAgain(): void
    {
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $this->portStrike(self::AGED_OUT_TIMES));

        $titles = $this->fallbackTitlesOfTheStory([], [new StoredStoryModel(1, $ids, $ids[0], true)]);

        self::assertCount(1, $titles);
        self::assertContains($titles[0], self::LATER_HEADLINES);
    }

    public function testATitledStoryWhoseTitleEntryIsStillRecentKeepsIt(): void
    {
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $this->portStrike(self::AGED_OUT_TIMES));

        $titles = $this->fallbackTitlesOfTheStory([], [new StoredStoryModel(1, $ids, $ids[1], true)]);

        self::assertSame([], $titles);
    }

    public function testAStoryWhoseOutletsAreAllOlderThanTwelveHoursStillTakesATitle(): void
    {
        $outlets = $this->portStrike(['2031-05-13 01:00:00', '2031-05-13 02:00:00']);
        $this->fixtures->postSharing(
            $this->fixtures->feed('poster', SocialNetwork::Mastodon),
            self::CENTRED_HEADLINE,
            '2031-05-13 20:00:00',
            (string) $outlets[0]->getUrl(),
        );
        $this->fixtures->flush();

        $titles = $this->fallbackTitlesOfTheStory([]);

        self::assertCount(1, $titles);
        self::assertContains($titles[0], [self::CENTRED_HEADLINE, self::LATER_HEADLINES[0]]);
    }

    /**
     * @param list<Entry>             $tickered the entries whose title turns to ticker marks once the story is grouped
     * @param list<StoredStoryModel>  $stored
     *
     * @return list<string> the fallback titles the story's assignments received
     */
    private function fallbackTitlesOfTheStory(array $tickered, array $stored = []): array
    {
        $grouping = TrendingWiring::grouping($this->entityManager, $this->clock);
        $run = $grouping->collect($this->fixtures->owner()->requireId(), TrendingWindow::Week);
        $stories = $grouping->stories($run);
        self::assertCount(1, $stories);
        foreach ($tickered as $entry) {
            $this->retitle($entry, self::TICKER_ONLY);
        }

        $match = $this->titled($run, $stories, $stored);

        return array_values(array_filter(
            array_map(static fn ($assignment): ?string => $assignment->fallbackTitle?->title, $match->assignments),
            static fn (?string $title): bool => $title !== null,
        ));
    }

    /**
     * @param list<TrendingStoryModel> $stories
     * @param list<StoredStoryModel>   $stored
     */
    private function titled(TrendingRun $run, array $stories, array $stored): StoryMatchModel
    {
        return TrendingWiring::fallbackTitles($this->entityManager)->titled(
            $run,
            (new StoryMatching())->reshape($stories, $stored),
            $stored,
            static fn (StoryAssignmentModel $assignment, StoredStoryModel $story): bool
                => $story->keepsItsFallbackAgainst($assignment->group),
        );
    }

    /**
     * @param list<string> $times one German outlet per time, the first carrying the best-centred headline
     *
     * @return list<Entry>
     */
    private function portStrike(
        array $times = ['2031-05-14 08:00:00', '2031-05-14 09:00:00', '2031-05-14 10:00:00'],
    ): array {
        $entries = [];
        $titles = [self::CENTRED_HEADLINE, ...self::LATER_HEADLINES];
        foreach ($times as $index => $time) {
            $feed = $this->fixtures->feed('outlet' . $index);
            $feed->recordTraits($feed->getTraits()->withLanguage(FeedLanguage::German));
            $url = $feed->getUrl() . '/' . md5($titles[$index]);
            $entries[] = $this->fixtures->article($feed, $titles[$index], $time, $url);
        }
        $this->fixtures->flush();

        return $entries;
    }

    private function retitle(Entry $entry, string $title): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry SET title = ? WHERE id = ?',
            [$title, $entry->requireId()],
        );
    }
}
