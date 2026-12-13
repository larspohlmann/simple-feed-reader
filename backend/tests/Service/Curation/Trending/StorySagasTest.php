<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Curation\Trending\StorySagas;
use App\Service\Curation\Trending\Support\GroupProfiles;
use App\Tests\Support\TrendingRuns;
use PHPUnit\Framework\TestCase;

final class StorySagasTest extends TestCase
{
    private const string MONDAY = '2031-05-01 08:00:00';
    private const string FRIDAY = '2031-05-05 08:00:00';

    private TrendingRun $run;

    protected function setUp(): void
    {
        $this->run = TrendingRuns::of(TrendingWindow::Week);
    }

    public function testTwoStoriesOfOneSagaDaysApartJoin(): void
    {
        $monday = $this->addStory(1, 'Kalbo Paskel Gimbor Hodrin', self::MONDAY);
        $friday = $this->addStory(4, 'Kalbo Paskel Gimbor Lumpo', self::FRIDAY);
        self::assertGreaterThanOrEqual(StorySagas::SAGA_SIMILARITY, $this->computeSimilarity($monday, $friday));

        $sagas = $this->joinSagas([$monday, $friday]);

        self::assertCount(1, $sagas);
        self::assertSame([1, 2, 3, 4, 5, 6], $sagas[0]->entryIds());
        self::assertEquals($monday->firstSeen, $sagas[0]->firstSeen);
        self::assertEquals($friday->lastSeen, $sagas[0]->lastSeen);
    }

    public function testDissimilarStoriesStayApart(): void
    {
        $first = $this->addStory(1, 'Trumbel Hopsik Lavren Moskut', self::MONDAY);
        $second = $this->addStory(4, 'Trumbel Fradel Quobin Wistel', self::FRIDAY);
        self::assertLessThan(StorySagas::SAGA_SIMILARITY, $this->computeSimilarity($first, $second));

        self::assertSame([$first, $second], $this->joinSagas([$first, $second]));
    }

    public function testAStoryOfTwoOutletsNeverJoins(): void
    {
        $threeOutlets = $this->addStory(1, 'Zorbel Quintar Pemla', self::MONDAY);
        $twoOutlets = $this->addStory(4, 'Zorbel Quintar Pemla', self::FRIDAY, [4, 5, 5]);
        self::assertSame(2, $twoOutlets->outletCount());

        self::assertSame([$threeOutlets, $twoOutlets], $this->joinSagas([$threeOutlets, $twoOutlets]));
    }

    public function testASmallStoryAheadOfASagaLeavesTheSagaWhole(): void
    {
        $twoOutlets = $this->addStory(1, 'Ulmira Sevpot Kandor', self::MONDAY, [1, 2, 2]);
        $first = $this->addStory(4, 'Zorbel Quintar Pemla', self::MONDAY);
        $second = $this->addStory(7, 'Zorbel Quintar Pemla', self::FRIDAY);

        $sagas = $this->joinSagas([$twoOutlets, $first, $second]);

        self::assertCount(2, $sagas);
        self::assertSame($twoOutlets, $sagas[0]);
        self::assertSame([4, 5, 6, 7, 8, 9], $sagas[1]->entryIds());
    }

    public function testAChainOfSimilarStoriesBecomesOneSaga(): void
    {
        $first = $this->addStory(1, 'Kalbo Paskel Gimbor', self::MONDAY);
        $middle = $this->addStory(4, 'Kalbo Paskel Gimbor Hodrin Lumpo Fradel', self::MONDAY);
        $last = $this->addStory(7, 'Hodrin Lumpo Fradel', self::FRIDAY);
        self::assertGreaterThanOrEqual(StorySagas::SAGA_SIMILARITY, $this->computeSimilarity($first, $middle));
        self::assertGreaterThanOrEqual(StorySagas::SAGA_SIMILARITY, $this->computeSimilarity($middle, $last));
        self::assertLessThan(StorySagas::SAGA_SIMILARITY, $this->computeSimilarity($first, $last));

        $sagas = $this->joinSagas([$first, $last, $middle]);

        self::assertCount(1, $sagas);
        self::assertSame(range(1, 9), $sagas[0]->entryIds());
    }

    public function testASagaTakesThePlaceOfItsEarliestStory(): void
    {
        $first = $this->addStory(1, 'Zorbel Quintar Pemla', self::MONDAY);
        $other = $this->addStory(4, 'Ulmira Sevpot Kandor', self::MONDAY);
        $second = $this->addStory(7, 'Zorbel Quintar Pemla', self::FRIDAY);

        $sagas = $this->joinSagas([$first, $other, $second]);

        self::assertCount(2, $sagas);
        self::assertSame([1, 2, 3, 7, 8, 9], $sagas[0]->entryIds());
        self::assertSame($other, $sagas[1]);
    }

    public function testJoinedMembersAreOrderedByEntryId(): void
    {
        $earlierIds = $this->addStory(1, 'Zorbel Quintar Pemla', self::FRIDAY);
        $laterIds = $this->addStory(4, 'Zorbel Quintar Pemla', self::MONDAY);
        $unordered = $this->buildStory([6, 4, 5]);

        $sagas = $this->joinSagas([$unordered, $earlierIds]);

        self::assertSame([1, 2, 3, 4, 5, 6], $sagas[0]->entryIds());
        self::assertEquals($laterIds->firstSeen, $sagas[0]->firstSeen);
        self::assertEquals($earlierIds->lastSeen, $sagas[0]->lastSeen);
    }

    /**
     * @param list<TrendingStoryModel> $stories
     *
     * @return list<TrendingStoryModel>
     */
    private function joinSagas(array $stories): array
    {
        return new StorySagas()->joinSagas($this->run, $stories);
    }

    private function computeSimilarity(TrendingStoryModel $one, TrendingStoryModel $other): float
    {
        return GroupProfiles::build($this->run, $one->entryIds())
            ->computeSimilarity(GroupProfiles::build($this->run, $other->entryIds()));
    }

    /** @param non-empty-list<int>|null $feedIds one entry per feed id, entry ids counting up; default one feed each */
    private function addStory(
        int $firstEntryId,
        string $headline,
        string $publishedAt,
        ?array $feedIds = null,
    ): TrendingStoryModel {
        $entryIds = [];
        foreach ($feedIds ?? range($firstEntryId, $firstEntryId + 2) as $offset => $feedId) {
            $entryId = $firstEntryId + $offset;
            $minutesLater = (new \DateTimeImmutable($publishedAt))->modify(\sprintf('+%d minutes', $offset));
            $entry = TrendingRuns::entry($entryId, $feedId, $headline, $minutesLater->format('Y-m-d H:i:s'));
            $this->run->add($entry, [], TrendingRuns::analyse($entry));
            $entryIds[] = $entryId;
        }

        return $this->buildStory($entryIds);
    }

    /** @param non-empty-list<int> $entryIds */
    private function buildStory(array $entryIds): TrendingStoryModel
    {
        $times = array_map($this->run->timeline->readEffectiveTime(...), $entryIds);

        return new TrendingStoryModel(
            array_map($this->run->readMember(...), $entryIds),
            new \DateTimeImmutable('@' . min($times)),
            new \DateTimeImmutable('@' . max($times)),
        );
    }
}
