<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Entity\Entry;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\TrendingStory;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Exception\TrendingBuildBusyException;
use App\Service\Curation\Trending\Model\TrendingTickReportModel;
use App\Service\Curation\Trending\TrendingBuildLock;
use App\Tests\DbTestCase;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingRuns;
use App\Tests\Support\TrendingWiring;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

final class TrendingDayTickTest extends DbTestCase
{
    private const string BUILT_AT = '2031-05-14 12:00:00';
    private const string TICKED_AT = '2031-05-14 12:05:00';

    private const string VOLCANO = TrendingRuns::VOLCANO_HEADLINE;
    private const string VOLCANO_TODAY = TrendingRuns::VOLCANO_REPLY_HEADLINE;
    private const string VOLCANO_LIVE = 'Island Vulkan Ausbruch live';
    private const string VOLCANO_AIRPORT = 'Vulkan Ausbruch Island: Flughafen zu';
    private const string VOLCANO_STILL_TODAY = 'Island Vulkan Ausbruch heute';
    private const string ELECTION = 'Wahl in Berlin';
    private const string RAIL_STRIKE = 'Streik bei der Bahn';
    private const string AIRPORT_STRIKE = 'Flughafen Keflavik gesperrt Streik';
    private const string AIRPORT_STRIKE_TODAY = 'Streik Flughafen Keflavik gesperrt heute';
    private const string AIRPORT_STRIKE_LIVE = 'Streik Flughafen Keflavik gesperrt live';
    private const string VOLCANO_AND_AIRPORT = 'Vulkan Ausbruch Island Flughafen Keflavik gesperrt Streik';

    private TrendingFixtures $fixtures;

    private MockClock $clock;

    private LockFactory $lockFactory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new TrendingFixtures($this->entityManager);
        $this->clock = new MockClock(self::BUILT_AT, 'UTC');
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    public function testAnArticleArrivingAfterTheBuildJoinsItsStoryAndIsPlacedInTheDay(): void
    {
        $this->hafenstreikBuilt();
        [$storyId] = $this->storyIds();
        $weekPlacements = $this->placements(TrendingWindow::Week);
        $arrived = $this->fixtures->hafenstreik($this->fixtures->feed('delta'), 3, '2031-05-14 12:03:00');
        $this->fixtures->flush();

        $this->tick();

        self::assertSame([$storyId], $this->storyIds());
        self::assertSame(self::TICKED_AT, $this->joinedAt($storyId, $arrived));
        self::assertSame($storyId, $this->placements(TrendingWindow::Day)[$arrived->requireId()] ?? null);
        self::assertSame($weekPlacements, $this->placements(TrendingWindow::Week));
    }

    public function testAnArticleAWeekBuildMadeAMemberSinceIsPlacedInTheDayWithoutJoiningTwice(): void
    {
        $this->hafenstreikBuilt();
        [$storyId] = $this->storyIds();
        $arrived = $this->fixtures->hafenstreik($this->fixtures->feed('delta'), 3, '2031-05-14 12:03:00');
        $this->fixtures->flush();
        $this->clock->modify('2031-05-14 12:04:00');
        TrendingWiring::snapshotBuilder($this->entityManager, $this->clock)
            ->build($this->ownerId(), TrendingWindow::Week);
        self::assertSame('2031-05-14 12:04:00', $this->joinedAt($storyId, $arrived));
        self::assertArrayNotHasKey($arrived->requireId(), $this->placements(TrendingWindow::Day));

        $this->tick();

        self::assertSame([$storyId], $this->storyIds());
        self::assertSame('2031-05-14 12:04:00', $this->joinedAt($storyId, $arrived));
        self::assertSame($storyId, $this->placements(TrendingWindow::Day)[$arrived->requireId()] ?? null);
    }

    public function testAnArticleTheMergedStoryAlreadyHoldsMovesToTheSurvivorWithoutJoiningTwice(): void
    {
        $volcano = $this->entries([self::VOLCANO, self::VOLCANO_TODAY, self::VOLCANO_LIVE, self::VOLCANO_AIRPORT]);
        $this->buildDay();
        [$survivorId] = $this->storyIds();
        $younger = $this->splitOff($survivorId, $volcano[2], $volcano[3]);
        $bridge = $this->arrive(self::VOLCANO_STILL_TODAY);
        $this->fixtures->join($younger, '2031-05-14 12:04:00', $bridge);

        $this->tick();

        self::assertSame([$survivorId], $this->storyIds());
        self::assertSame('2031-05-14 12:04:00', $this->joinedAt($survivorId, $bridge));
        self::assertSame($survivorId, $this->placements(TrendingWindow::Day)[$bridge->requireId()] ?? null);
    }

    public function testTwoArrivingArticlesFromTwoFeedsBecomeANewStoryWithAFallbackTitle(): void
    {
        $this->hafenstreikBuilt();
        [$storyId] = $this->storyIds();
        $first = $this->fixtures->entry($this->fixtures->feed('reykjavik'), self::VOLCANO, '2031-05-14 12:01:00');
        $second = $this->fixtures->entry($this->fixtures->feed('akureyri'), self::VOLCANO_TODAY, '2031-05-14 12:02:00');
        $this->fixtures->flush();

        $this->tick();

        $newStoryId = array_values(array_diff($this->storyIds(), [$storyId]))[0] ?? null;
        self::assertNotNull($newStoryId);
        self::assertNotNull($this->fallbackTitle($newStoryId));
        $dayPlacements = $this->placements(TrendingWindow::Day);
        self::assertSame($newStoryId, $dayPlacements[$first->requireId()] ?? null);
        self::assertSame($newStoryId, $dayPlacements[$second->requireId()] ?? null);
    }

    public function testAnArticleBridgingTwoStoriesMergesThemIntoTheOlder(): void
    {
        $volcano = $this->entries([self::VOLCANO, self::VOLCANO_TODAY, self::VOLCANO_LIVE, self::VOLCANO_AIRPORT]);
        $this->buildDay();
        self::assertCount(1, $this->storyIds());
        [$survivorId] = $this->storyIds();
        $younger = $this->splitOff($survivorId, $volcano[2], $volcano[3]);
        $this->fixtures->follow($this->fixtures->owner(), $younger, '2031-05-14 11:00:00');
        $this->connection()->executeStatement(
            'UPDATE trending_story SET llm_title_member_count = 4 WHERE id = ?',
            [$survivorId],
        );
        $this->arrive(self::VOLCANO_STILL_TODAY);

        $this->tick();

        self::assertSame([$survivorId], $this->storyIds());
        self::assertSame(
            [$survivorId],
            $this->intColumn('SELECT story_id FROM trending_story_follow'),
        );
        self::assertSame(
            [0],
            $this->intColumn('SELECT llm_title_member_count FROM trending_story WHERE id = ' . $survivorId),
        );
    }

    public function testTheNextDayBuildGivesTheGroupBackToTheBigStoryAndNotToASideStoryInsideIt(): void
    {
        $entries = $this->entries([
            self::VOLCANO, self::VOLCANO_TODAY, self::VOLCANO_LIVE, self::VOLCANO_AIRPORT, self::VOLCANO_STILL_TODAY,
            self::ELECTION,
        ]);
        $volcano = \array_slice($entries, 0, 5);
        $election = $entries[5];
        $this->buildDay();
        self::assertCount(1, $this->storyIds());
        [$bigStoryId] = $this->storyIds();
        $bigStory = $this->entityManager->find(TrendingStory::class, $bigStoryId);
        self::assertNotNull($bigStory);
        $this->fixtures->join($bigStory, '2031-05-14 11:30:00', $election);
        $sideStory = $this->splitOff($bigStoryId, $volcano[3], $volcano[4]);
        $this->clock->modify('2031-05-14 13:00:00');

        TrendingWiring::snapshotBuilder($this->entityManager, $this->clock)
            ->build($this->ownerId(), TrendingWindow::Day);

        $dayPlacements = $this->placements(TrendingWindow::Day);
        foreach ($volcano as $member) {
            self::assertSame($bigStoryId, $dayPlacements[$member->requireId()] ?? null);
        }
        self::assertNotContains($sideStory->requireId(), $dayPlacements);
    }

    public function testANearBridgeMergesNothing(): void
    {
        $this->entries([self::VOLCANO, self::VOLCANO_TODAY, self::AIRPORT_STRIKE, self::AIRPORT_STRIKE_TODAY]);
        $this->buildDay();
        $storyIds = $this->storyIds();
        self::assertCount(2, $storyIds);
        $bridge = $this->arrive(self::VOLCANO_AND_AIRPORT);

        $this->tick();

        self::assertSame($storyIds, $this->storyIds());
        self::assertContains($this->placements(TrendingWindow::Day)[$bridge->requireId()] ?? null, $storyIds);
    }

    public function testAnArrivedMemberOfOneStoryLinkingToAnotherStaysInItsOwnOnly(): void
    {
        $entries = $this->entries(
            [self::VOLCANO, self::VOLCANO_TODAY, self::AIRPORT_STRIKE, self::AIRPORT_STRIKE_TODAY],
        );
        $this->buildDay();
        $volcanoStoryId = $this->placements(TrendingWindow::Day)[$entries[0]->requireId()] ?? null;
        self::assertNotNull($volcanoStoryId);
        $volcanoStory = $this->entityManager->find(TrendingStory::class, $volcanoStoryId);
        self::assertNotNull($volcanoStory);
        $member = $this->arrive(self::AIRPORT_STRIKE_LIVE);
        $this->fixtures->join($volcanoStory, '2031-05-14 12:04:00', $member);
        $this->fixtures->place(TrendingWindow::Week, $volcanoStory, $member);

        $this->tick();

        self::assertSame(
            [$volcanoStoryId],
            $this->intColumn('SELECT story_id FROM trending_story_entry WHERE entry_id = ' . $member->requireId()),
        );
        self::assertSame($volcanoStoryId, $this->placements(TrendingWindow::Day)[$member->requireId()] ?? null);
    }

    public function testAnOlderMemberTheDayDoesNotPlaceStaysInItsStoryWhenAnArrivalLinksToIt(): void
    {
        [$election, $railStrike, $volcano] = $this->entries([self::ELECTION, self::RAIL_STRIKE, self::VOLCANO]);
        $this->buildDay();
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $election, $railStrike);
        $this->fixtures->join($story, '2031-05-14 11:00:00', $volcano);
        $this->fixtures->place(TrendingWindow::Week, $story, $volcano);
        $this->arrive(self::VOLCANO_TODAY);

        $this->tick();

        self::assertSame([$story->requireId()], $this->storyIds());
        self::assertSame(
            [$story->requireId()],
            $this->intColumn('SELECT story_id FROM trending_story_entry WHERE entry_id = ' . $volcano->requireId()),
        );
    }

    public function testATickRightAfterABuildWithNothingNewChangesNoStory(): void
    {
        $this->hafenstreikBuilt();
        $members = $this->countRows('trending_story_entry');
        $placements = $this->countRows('trending_story_placement');

        $report = $this->tick();

        self::assertSame(0, $report->arrivedCount);
        self::assertSame($members, $this->countRows('trending_story_entry'));
        self::assertSame($placements, $this->countRows('trending_story_placement'));
        self::assertSame(
            [self::TICKED_AT],
            $this->connection()->fetchFirstColumn("SELECT ticked_at FROM trending_snapshot WHERE time_window = 'day'"),
        );
    }

    public function testAnEntryTheDayAlreadyPlacesArrivingAgainCountsAsNoArrival(): void
    {
        $this->hafenstreikBuilt();
        $storyIds = $this->storyIds();
        $placements = $this->placements(TrendingWindow::Day);
        $this->connection()->executeStatement(
            "UPDATE trending_entry_analysis SET analysed_at = '2031-05-14 12:03:00' WHERE entry_id = ?",
            [array_key_first($placements)],
        );

        $report = $this->tick();

        self::assertSame(0, $report->arrivedCount);
        self::assertSame($storyIds, $this->storyIds());
        self::assertSame($placements, $this->placements(TrendingWindow::Day));
        self::assertSame(
            [self::TICKED_AT],
            $this->connection()->fetchFirstColumn("SELECT ticked_at FROM trending_snapshot WHERE time_window = 'day'"),
        );
    }

    public function testATickThatGrowsAStoryStoresTheLateCardOfItsPost(): void
    {
        $this->hafenstreik();
        $post = $this->fixtures->hafenstreik(
            $this->fixtures->feed('ann', SocialNetwork::Lemmy),
            3,
            '2031-05-14 09:30:00',
        );
        $this->fixtures->flush();
        $this->buildDay();
        [$storyId] = $this->storyIds();
        $card = new LinkCardContent('https://news.example.com/hafen', 'Hamburg steht still', null, null, 'News');
        $this->entityManager->persist(new LinkCard($post, 0, SharedLinks::of($this->entityManager, $card)));
        $this->fixtures->hafenstreik($this->fixtures->feed('delta'), 4, '2031-05-14 12:03:00');
        $this->fixtures->flush();

        $this->tick();

        self::assertSame(
            ['news.example.com'],
            $this->connection()->fetchFirstColumn(
                'SELECT article_site FROM trending_story_entry WHERE entry_id = ?',
                [$post->requireId()],
            ),
        );
        self::assertSame(self::BUILT_AT, $this->joinedAt($storyId, $post));
    }

    public function testADayPlacementWhoseEntryLeftTheWindowIsRemoved(): void
    {
        $leaving = $this->fixtures->hafenstreik($this->fixtures->feed('alpha'), 0, '2031-05-13 12:02:00');
        $staying = [
            $this->fixtures->hafenstreik($this->fixtures->feed('beta'), 1, '2031-05-14 09:00:00'),
            $this->fixtures->hafenstreik($this->fixtures->feed('gamma'), 2, '2031-05-14 09:30:00'),
        ];
        $this->buildDay();
        self::assertArrayHasKey($leaving->requireId(), $this->placements(TrendingWindow::Day));

        $this->tick();

        self::assertSame(
            TrendingFixtures::entryIds($staying),
            array_keys($this->placements(TrendingWindow::Day)),
        );
    }

    public function testTheTickIsRecordedAndMovesTheLatestUpdate(): void
    {
        $this->hafenstreikBuilt();

        $this->tick();

        $lastBuilds = TrendingWiring::snapshots($this->entityManager)->lastBuilds($this->ownerId());
        self::assertSame(self::TICKED_AT, $lastBuilds->findUpdatedAt(TrendingWindow::Day)?->format('Y-m-d H:i:s'));
        self::assertSame(self::BUILT_AT, $lastBuilds->findBuiltAt(TrendingWindow::Day)?->format('Y-m-d H:i:s'));
    }

    public function testATickWhileABuildHoldsTheLockThrowsBusyAndWritesNothing(): void
    {
        $this->hafenstreikBuilt();
        $members = $this->countRows('trending_story_entry');
        $this->fixtures->hafenstreik($this->fixtures->feed('delta'), 3, '2031-05-14 12:03:00');
        $this->fixtures->flush();
        $building = $this->lockFactory->createLock(TrendingBuildLock::buildName($this->ownerId()));
        $building->acquire();

        try {
            $this->tick();
            self::fail('a tick overlapping a build must not run');
        } catch (TrendingBuildBusyException) {
        }

        self::assertSame($members, $this->countRows('trending_story_entry'));
        self::assertSame([null], $this->connection()->fetchFirstColumn(
            "SELECT ticked_at FROM trending_snapshot WHERE time_window = 'day'",
        ));
    }

    public function testTheTickReleasesItsLock(): void
    {
        $this->hafenstreikBuilt();
        $keepingLocks = new class (new InMemoryStore()) extends LockFactory {
            /** @var list<SharedLockInterface> held here, so no destructor releases one */
            public array $created = [];

            #[\Override]
            public function createLock(
                string $resource,
                ?float $ttl = 300.0,
                bool $autoRelease = true,
            ): SharedLockInterface {
                $lock = parent::createLock($resource, $ttl, $autoRelease);
                $this->created[] = $lock;

                return $lock;
            }
        };
        $this->clock->modify(self::TICKED_AT);

        TrendingWiring::dayTick($this->entityManager, $this->clock, $keepingLocks)->tick($this->ownerId());

        self::assertCount(1, $keepingLocks->created);
        self::assertTrue(
            $keepingLocks->createLock(TrendingBuildLock::buildName($this->ownerId()))->acquire(),
        );
    }

    public function testAWindowNeverBuiltIsLeftToTheFullBuild(): void
    {
        $this->hafenstreik();

        $report = $this->tick();

        self::assertEquals(
            TrendingTickReportModel::nothingArrived($this->ownerId(), new \DateTimeImmutable(self::TICKED_AT)),
            $report,
        );
        self::assertSame([], $this->storyIds());
        self::assertSame(0, $this->countRows('trending_snapshot'));
        self::assertSame(0, $this->countRows('trending_entry_analysis'));
    }

    private function hafenstreikBuilt(): void
    {
        $this->hafenstreik();
        $this->buildDay();
    }

    private function hafenstreik(): void
    {
        foreach (['alpha', 'beta', 'gamma'] as $variant => $name) {
            $this->fixtures->hafenstreik(
                $this->fixtures->feed($name),
                $variant,
                \sprintf('2031-05-14 %02d:00:00', 9 + $variant),
            );
        }
        $this->fixtures->flush();
    }

    /**
     * @param list<string> $headlines one entry each, in its own feed, half an hour apart from 09:00
     *
     * @return list<Entry>
     */
    private function entries(array $headlines): array
    {
        $entries = [];
        foreach ($headlines as $index => $headline) {
            $entries[] = $this->fixtures->entry(
                $this->fixtures->feed('outlet' . $index),
                $headline,
                new \DateTimeImmutable('2031-05-14 09:00:00')->modify(\sprintf('+%d minutes', 30 * $index))
                    ->format('Y-m-d H:i:s'),
            );
        }
        $this->fixtures->flush();

        return $entries;
    }

    private function arrive(string $headline): Entry
    {
        $entry = $this->fixtures->entry($this->fixtures->feed('arriving'), $headline, '2031-05-14 12:03:00');
        $this->fixtures->flush();

        return $entry;
    }

    /** Both windows are built at 12:00, as the rebuild builds every window never built. */
    private function buildDay(): void
    {
        $this->fixtures->owner()->setLastLoginAt(new \DateTimeImmutable('2031-05-14 11:00:00'));
        $this->fixtures->flush();
        TrendingWiring::rebuild($this->entityManager, $this->registry(), $this->clock, $this->lockFactory)
            ->rebuildDue();
    }

    private function tick(): TrendingTickReportModel
    {
        $this->clock->modify(self::TICKED_AT);

        return TrendingWiring::dayTick($this->entityManager, $this->clock, $this->lockFactory)->tick($this->ownerId());
    }

    /** A younger story holding $members on its own, as a week build's split leaves the day window. */
    private function splitOff(int $storyId, Entry ...$members): TrendingStory
    {
        $this->connection()->executeStatement(
            'DELETE FROM trending_story_entry WHERE story_id = ? AND entry_id IN (?, ?)',
            [$storyId, ...TrendingFixtures::entryIds(array_values($members))],
        );

        return $this->fixtures->story(TrendingWindow::Day, '2031-05-14 11:00:00', ...$members);
    }

    /** @return list<int> */
    private function storyIds(): array
    {
        return $this->intColumn('SELECT id FROM trending_story ORDER BY id');
    }

    /** @return array<int, int> story id by entry id, ascending */
    private function placements(TrendingWindow $window): array
    {
        /** @var array<int, int|string> $placements */
        $placements = $this->connection()->fetchAllKeyValue(
            'SELECT entry_id, story_id FROM trending_story_placement WHERE time_window = ? ORDER BY entry_id',
            [$window->value],
        );

        return array_map(intval(...), $placements);
    }

    private function joinedAt(int $storyId, Entry $entry): mixed
    {
        return $this->connection()->fetchOne(
            'SELECT joined_at FROM trending_story_entry WHERE story_id = ? AND entry_id = ?',
            [$storyId, $entry->requireId()],
        );
    }

    private function fallbackTitle(int $storyId): mixed
    {
        return $this->connection()->fetchOne('SELECT fallback_title FROM trending_story WHERE id = ?', [$storyId]);
    }

    private function countRows(string $table): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM ' . $table);
        \assert(is_numeric($count));

        return (int) $count;
    }

    /** @return list<int> */
    private function intColumn(string $sql): array
    {
        $values = [];
        foreach ($this->connection()->fetchFirstColumn($sql) as $value) {
            self::assertIsNumeric($value);
            $values[] = (int) $value;
        }

        return $values;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function ownerId(): int
    {
        return $this->fixtures->owner()->requireId();
    }
}
