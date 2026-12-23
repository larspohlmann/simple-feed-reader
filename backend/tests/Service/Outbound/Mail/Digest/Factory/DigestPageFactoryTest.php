<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest\Factory;

use App\Service\Outbound\Mail\Digest\Factory\DigestPageFactory;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPageGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPageModel;
use PHPUnit\Framework\TestCase;

final class DigestPageFactoryTest extends TestCase
{
    private function entry(string $title): DigestEntryModel
    {
        return new DigestEntryModel($title, 'Feed', '', 'https://example.com/e', null, null, null);
    }

    private function group(string $term, int $count, int $totalCount): DigestGroupModel
    {
        $entries = array_map(fn (int $index): DigestEntryModel => $this->entry("{$term} {$index}"), range(1, $count));

        return new DigestGroupModel(
            $term,
            $totalCount,
            $entries,
            $totalCount > $count,
            "https://example.com/?q={$term}",
        );
    }

    public function testCapsTotalCardsAtTheBudget(): void
    {
        $model = new DigestModel(
            [$this->group('a', 10, 10), $this->group('b', 10, 10), $this->group('c', 10, 40)],
            60,
            '',
        );

        $page = (new DigestPageFactory())->build($model, 30);

        self::assertCount(10, $page->groups[0]->cards);
        self::assertSame(0, $page->groups[0]->remaining);
        self::assertCount(10, $page->groups[1]->cards);
        self::assertCount(10, $page->groups[2]->cards, 'The third group fills the budget to exactly 30.');
        self::assertSame(30, $page->groups[2]->remaining, 'Its 40 matches, minus the 10 shown.');
        self::assertSame(60, $page->totalCount);
    }

    public function testDealsTheCardsOutOnePerGroupInTurn(): void
    {
        $model = new DigestModel(
            [
                $this->group('a', 10, 10),
                $this->group('b', 10, 10),
                $this->group('c', 10, 10),
                $this->group('d', 10, 10),
            ],
            40,
            '',
        );

        $page = (new DigestPageFactory())->build($model, 30);

        self::assertSame([8, 8, 7, 7], $this->cardCounts($page));
        self::assertSame([2, 2, 3, 3], $this->remainingCounts($page));
    }

    public function testAShortGroupLeavesItsShareToTheOthers(): void
    {
        $model = new DigestModel(
            [$this->group('a', 30, 30), $this->group('b', 5, 5)],
            35,
            '',
        );

        $page = (new DigestPageFactory())->build($model, 30);

        self::assertSame([25, 5], $this->cardCounts($page));
        self::assertSame([5, 0], $this->remainingCounts($page));
    }

    public function testABudgetBelowTheGroupCountLeavesHeadingsOnly(): void
    {
        $model = new DigestModel(
            [$this->group('a', 3, 3), $this->group('b', 3, 3), $this->group('c', 3, 3)],
            9,
            '',
        );

        $page = (new DigestPageFactory())->build($model, 2);

        self::assertSame([1, 1, 0], $this->cardCounts($page));
        self::assertSame([2, 2, 3], $this->remainingCounts($page));
    }

    public function testKeepsEachGroupsFirstEntries(): void
    {
        $model = new DigestModel([$this->group('a', 10, 10)], 10, '');

        $page = (new DigestPageFactory())->build($model, 2);

        self::assertSame(
            ['a 1', 'a 2'],
            array_map(static fn (DigestEntryModel $card): string => $card->title, $page->groups[0]->cards),
        );
    }

    /**
     * A negative budget must still floor at zero cards, not slice with a negative
     * length (array_slice(..., 0, -1) would drop the last entry instead of taking
     * none).
     */
    public function testANegativeBudgetTakesNoCards(): void
    {
        $model = new DigestModel([$this->group('a', 3, 3)], 3, '');

        $page = (new DigestPageFactory())->build($model, -5);

        self::assertCount(0, $page->groups[0]->cards);
        self::assertSame(3, $page->groups[0]->remaining);
    }

    /** @return list<int> */
    private function cardCounts(DigestPageModel $page): array
    {
        return array_map(static fn (DigestPageGroupModel $group): int => \count($group->cards), $page->groups);
    }

    /** @return list<int> */
    private function remainingCounts(DigestPageModel $page): array
    {
        return array_map(static fn (DigestPageGroupModel $group): int => $group->remaining, $page->groups);
    }
}
