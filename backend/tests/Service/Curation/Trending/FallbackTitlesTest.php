<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Entity\Entry;
use App\Enum\FeedLanguage;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\HeadlinePoolModel;
use App\Service\Curation\Trending\Model\StoredStoryModel;
use App\Service\Curation\Trending\Model\StoryAssignmentModel;
use App\Service\Curation\Trending\Model\StoryMatchModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Curation\Trending\StoryMatching;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\Clock\MockClock;

final class FallbackTitlesTest extends DbTestCase
{
    private const string TICKER_ONLY = '+++';

    private const string CENTRED_HEADLINE = 'Hafenstreik legt Hamburg lahm';

    private const string POST_HEADLINE = 'Hamburgs Hafen steht still, kein Schiff wird entladen';

    private const array LATER_HEADLINES = ['Hafenstreik in Hamburg: Terminals lahm', 'Streik legt Hamburg lahm'];

    private const string SHARED_ARTICLE_URL = 'https://agency.example.com/hamburg-port-strike';

    private const array ENGLISH_HEADLINES = ['Port strike paralyses Hamburg', 'Hamburg port strike halts terminals'];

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
            self::POST_HEADLINE,
            '2031-05-13 20:00:00',
            (string) $outlets[0]->getUrl(),
        );
        $this->fixtures->flush();

        $titles = $this->fallbackTitlesOfTheStory([]);

        self::assertCount(1, $titles);
        self::assertContains($titles[0], [self::CENTRED_HEADLINE, self::LATER_HEADLINES[0]]);
        self::assertNotSame(self::POST_HEADLINE, $titles[0]);
    }

    public function testTwoOutletsInTheReadersLanguageOutweighAGermanMajority(): void
    {
        $this->joinIntoOneStory($this->portStrike(), $this->englishOutlets(2));

        $titles = $this->fallbackTitlesOfTheStory([], [], 'en');

        self::assertCount(1, $titles);
        self::assertContains($titles[0], self::ENGLISH_HEADLINES);
    }

    public function testOneOutletInTheReadersLanguageLeavesTheMajorityTitle(): void
    {
        $this->joinIntoOneStory($this->portStrike(), $this->englishOutlets(1));

        $titles = $this->fallbackTitlesOfTheStory([], [], 'en');

        self::assertCount(1, $titles);
        self::assertNotContains($titles[0], self::ENGLISH_HEADLINES);
    }

    public function testATitledStoryInTheMajorityLanguageIsRetitledForTheReader(): void
    {
        $germanEntries = $this->portStrike();
        $englishEntries = $this->englishOutlets(2);
        $this->joinIntoOneStory($germanEntries, $englishEntries);
        $german = array_map(static fn (Entry $entry): int => $entry->requireId(), $germanEntries);
        $english = array_map(static fn (Entry $entry): int => $entry->requireId(), $englishEntries);

        $titles = $this->fallbackTitlesOfTheStory(
            [],
            [new StoredStoryModel(1, [...$german, ...$english], $german[1], true)],
            'en',
        );

        self::assertCount(1, $titles);
        self::assertContains($titles[0], self::ENGLISH_HEADLINES);
    }

    /**
     * @param list<Entry>             $tickered the entries whose title turns to ticker marks once the story is grouped
     * @param list<StoredStoryModel>  $stored
     *
     * @return list<string> the fallback titles the story's assignments received
     */
    private function fallbackTitlesOfTheStory(array $tickered, array $stored = [], ?string $readerLocale = null): array
    {
        if ($readerLocale !== null) {
            $this->fixtures->owner()->setLocale($readerLocale);
            $this->fixtures->flush();
        }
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
            static fn (StoryAssignmentModel $assignment, StoredStoryModel $story, HeadlinePoolModel $pool): bool
                => $story->keepsItsFallbackAgainst($assignment->group) && !$pool->hasLostItsCurrentEntry(),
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

    /** @return list<Entry> */
    private function englishOutlets(int $count): array
    {
        $entries = [];
        for ($index = 0; $index < $count; ++$index) {
            $feed = $this->fixtures->feed('english' . $index);
            $feed->recordTraits($feed->getTraits()->withLanguage(FeedLanguage::English));
            $url = $feed->getUrl() . '/' . md5(self::ENGLISH_HEADLINES[$index]);
            $entries[] = $this->fixtures->article(
                $feed,
                self::ENGLISH_HEADLINES[$index],
                '2031-05-14 0' . (8 + $index) . ':30:00',
                $url,
            );
        }
        $this->fixtures->flush();

        return $entries;
    }

    /**
     * @param list<Entry> $german
     * @param list<Entry> $english
     */
    private function joinIntoOneStory(array $german, array $english): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry SET url_hash = ? WHERE id IN (' . implode(',', array_map(
                static fn (Entry $entry): int => $entry->requireId(),
                [...$german, ...$english],
            )) . ')',
            [(new UrlNormalizer())->hash(self::SHARED_ARTICLE_URL)],
        );
    }

    private function retitle(Entry $entry, string $title): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry SET title = ? WHERE id = ?',
            [$title, $entry->requireId()],
        );
    }
}
