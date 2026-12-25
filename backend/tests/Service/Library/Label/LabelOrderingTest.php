<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label;

use App\Entity\Label;
use App\Entity\LabelPositions;
use App\Entity\LabelStyle;
use App\Entity\User;
use App\Enum\LabelCollection;
use App\Exception\InvalidSelectionException;
use App\Repository\LabelRepository;
use App\Service\Library\Label\LabelOrdering;
use App\Service\Library\Label\Model\RestoredLabelModel;
use App\Tests\DbTestCase;
use App\Tests\Support\PersistsLabels;
use App\Tests\Support\SeedsUsers;
use PHPUnit\Framework\Attributes\DataProvider;

final class LabelOrderingTest extends DbTestCase
{
    use PersistsLabels;
    use SeedsUsers;

    private const string SET_MESSAGE = 'labelIds must list exactly all of your labels.';

    public function testReorderSetsEachPositionInLabelsToItsIndex(): void
    {
        $user = $this->user('label-orderer@example.com');
        $seeded = $this->labels()->findForUser($user->requireId())[0];
        $first = $this->persistLabel($user, 'A', 1);
        $second = $this->persistLabel($user, 'B', 2);
        $third = $this->persistLabel($user, 'C', 3);

        $this->ordering()->reorder(
            $user,
            LabelCollection::Labeled,
            [$third->requireId(), $first->requireId(), $second->requireId(), $seeded->requireId()],
        );

        $this->entityManager->clear();
        $reloaded = $this->labels()->findForUser($user->requireId());
        self::assertSame(
            ['C', 'A', 'B', 'Read later'],
            array_map(static fn (Label $label): string => $label->getName(), $reloaded),
        );
        self::assertSame(
            [0, 1, 2, 3],
            array_map(static fn (Label $label): int => $label->getPositions()->labeled, $reloaded),
        );
    }

    #[DataProvider('collections')]
    public function testReorderMovesTheNamedCollectionOnly(LabelCollection $collection): void
    {
        $user = $this->user('label-one-collection@example.com');
        $seeded = $this->labels()->findForUser($user->requireId())[0];
        $first = $this->persistLabel($user, 'A', 1);
        $second = $this->persistLabel($user, 'B', 2);
        $third = $this->persistLabel($user, 'C', 3);
        $ordered = [$third, $first, $seeded, $second];
        $expected = [];
        foreach ($ordered as $index => $label) {
            $expected[$label->requireId()] = $label->getPositions()->withPositionIn($collection, $index);
        }

        $this->ordering()->reorder(
            $user,
            $collection,
            array_map(static fn (Label $label): int => $label->requireId(), $ordered),
        );

        $this->entityManager->clear();
        $stored = [];
        foreach ($this->labels()->findForUser($user->requireId()) as $label) {
            $stored[$label->requireId()] = $label->getPositions();
        }
        self::assertEquals($expected, $stored);
    }

    /** @return iterable<string, array{LabelCollection}> */
    public static function collections(): iterable
    {
        foreach (LabelCollection::cases() as $collection) {
            yield $collection->value => [$collection];
        }
    }

    public function testReorderRefusesAMissingLabel(): void
    {
        $user = $this->user('label-missing@example.com');
        $first = $this->persistLabel($user, 'A', 0);
        $this->persistLabel($user, 'B', 1);

        $this->expectException(InvalidSelectionException::class);
        $this->expectExceptionMessage(self::SET_MESSAGE);
        $this->ordering()->reorder($user, LabelCollection::Labeled, [$first->requireId()]);
    }

    public function testReorderRefusesAnotherUsersLabel(): void
    {
        $user = $this->user('label-owner-orderer@example.com');
        $own = $this->persistLabel($user, 'A', 0);
        $stranger = $this->persistLabel($this->user('label-stranger-orderer@example.com'), 'B', 0);

        $this->expectException(InvalidSelectionException::class);
        $this->expectExceptionMessage(self::SET_MESSAGE);
        $this->ordering()->reorder($user, LabelCollection::Labeled, [$own->requireId(), $stranger->requireId()]);
    }

    public function testReorderRefusesARepeatedId(): void
    {
        $user = $this->user('label-repeat@example.com');
        $first = $this->persistLabel($user, 'A', 0);
        $this->persistLabel($user, 'B', 1);

        $this->expectException(InvalidSelectionException::class);
        $this->expectExceptionMessage(self::SET_MESSAGE);
        $this->ordering()->reorder($user, LabelCollection::Labeled, [$first->requireId(), $first->requireId()]);
    }

    public function testOrderRestoredPutsListedFirstThenTheRestAlphabetically(): void
    {
        $user = $this->user('label-restored-order@example.com');
        $this->persistLabel($user, 'beta', 0);
        $this->persistLabel($user, 'Alpha', 1);
        $this->persistLabel($user, 'Zed', 2);

        $this->ordering()->orderRestored($user, $this->restored('Zed'));

        self::assertSame(['Zed', 'Alpha', 'beta', 'Read later'], $this->reloadedNames($user));
        self::assertEquals(self::buildSharedPositions(4), $this->reloadedPositions($user));
    }

    public function testOrderRestoredOrdersCaseOnlyTwinsById(): void
    {
        $user = $this->user('label-restored-twins@example.com');
        $this->persistLabel($user, 'b', 0);
        $this->persistLabel($user, 'a', 1);
        $this->persistLabel($user, 'A', 2);

        $this->ordering()->orderRestored($user, []);

        self::assertSame(['a', 'A', 'b', 'Read later'], $this->reloadedNames($user));
    }

    public function testOrderRestoredGivesACaseVariantDuplicateTheFirstListedStyle(): void
    {
        $user = $this->user('label-restored-style@example.com');
        $this->persistLabel($user, 'Work', 0);
        $this->persistLabel($user, 'Other', 1);

        $this->ordering()->orderRestored($user, [
            new RestoredLabelModel('WORK', new LabelStyle('#0000ff', 'star'), LabelPositions::fromSharedPosition(1)),
            new RestoredLabelModel(
                'work',
                new LabelStyle('#ff8800', 'restaurant'),
                LabelPositions::fromSharedPosition(0),
            ),
        ]);

        $this->entityManager->clear();
        $work = $this->labels()->findForUserByName($user->requireId(), 'Work');
        $other = $this->labels()->findForUserByName($user->requireId(), 'Other');
        self::assertEquals(new LabelStyle('#ff8800', 'restaurant'), $work?->getStyle());
        self::assertEquals(new LabelStyle(), $other?->getStyle());
    }

    public function testOrderRestoredCreatesAListedNameTheAccountLacks(): void
    {
        $user = $this->user('label-restored-new@example.com');
        $this->persistLabel($user, 'Old', 0);

        $this->ordering()->orderRestored($user, $this->restored('New', 'Old'));

        self::assertSame(['New', 'Old', 'Read later'], $this->reloadedNames($user));
    }

    public function testOrderRestoredResolvesARepeatedOrCaseShiftedNameToOneLabelAtItsFirstPlace(): void
    {
        $user = $this->user('label-restored-repeat@example.com');
        $this->persistLabel($user, 'Work', 0);
        $this->persistLabel($user, 'Home', 1);

        $this->ordering()->orderRestored($user, $this->restored('Home', 'work', 'HOME', 'Work'));

        self::assertSame(['Home', 'Work', 'Read later'], $this->reloadedNames($user));
        self::assertEquals(self::buildSharedPositions(3), $this->reloadedPositions($user));
    }

    public function testOrderRestoredKeepsEachCollectionsOwnOrder(): void
    {
        $user = $this->user('label-restored-collections@example.com');

        $this->ordering()->orderRestored($user, [
            self::buildRestored('C', new LabelPositions(2, 1, 0)),
            self::buildRestored('A', new LabelPositions(0, 2, 1)),
            self::buildRestored('B', new LabelPositions(1, 0, 2)),
        ]);

        self::assertEquals(
            [
                'A' => new LabelPositions(0, 2, 1),
                'B' => new LabelPositions(1, 0, 2),
                'C' => new LabelPositions(2, 1, 0),
                'Read later' => new LabelPositions(3, 3, 3),
            ],
            $this->reloadedPositionsByName($user),
        );
    }

    public function testOrderRestoredGivesARepeatedNameTheFirstPlacesInEveryCollection(): void
    {
        $user = $this->user('label-restored-twice@example.com');

        $this->ordering()->orderRestored($user, [
            self::buildRestored('a', new LabelPositions(3, 0, 0)),
            self::buildRestored('B', new LabelPositions(1, 1, 1)),
            self::buildRestored('A', new LabelPositions(0, 2, 2)),
        ]);

        self::assertEquals(
            [
                'A' => new LabelPositions(0, 1, 1),
                'B' => new LabelPositions(1, 0, 0),
                'Read later' => new LabelPositions(2, 2, 2),
            ],
            $this->reloadedPositionsByName($user),
        );
    }

    public function testOrderRestoredSortsTheRestByTheirLowercasedNonAsciiNames(): void
    {
        $user = $this->user('label-restored-unicode@example.com');
        $this->persistLabel($user, 'äb', 0);
        $this->persistLabel($user, 'Äpfel', 1);

        $this->ordering()->orderRestored($user, []);

        self::assertSame(['Read later', 'äb', 'Äpfel'], $this->reloadedNames($user));
    }

    /** @return list<RestoredLabelModel> */
    private function restored(string ...$names): array
    {
        return array_map(
            static fn (int $index, string $name): RestoredLabelModel => self::buildRestored(
                $name,
                LabelPositions::fromSharedPosition($index),
            ),
            array_keys(array_values($names)),
            array_values($names),
        );
    }

    private static function buildRestored(string $name, LabelPositions $positions): RestoredLabelModel
    {
        return new RestoredLabelModel($name, new LabelStyle(), $positions);
    }

    /** @return array<string, LabelPositions> */
    private function reloadedPositionsByName(User $user): array
    {
        $this->entityManager->clear();
        $positions = [];
        foreach ($this->labels()->findForUser($user->requireId()) as $label) {
            $positions[$label->getName()] = $label->getPositions();
        }

        return $positions;
    }

    /** @return list<string> */
    private function reloadedNames(User $user): array
    {
        $this->entityManager->clear();

        return array_map(
            static fn (Label $label): string => $label->getName(),
            $this->labels()->findForUser($user->requireId()),
        );
    }

    /** @return list<LabelPositions> */
    private static function buildSharedPositions(int $count): array
    {
        return array_map(LabelPositions::fromSharedPosition(...), range(0, $count - 1));
    }

    /** @return list<LabelPositions> */
    private function reloadedPositions(User $user): array
    {
        $this->entityManager->clear();

        return array_map(
            static fn (Label $label): LabelPositions => $label->getPositions(),
            $this->labels()->findForUser($user->requireId()),
        );
    }

    private function ordering(): LabelOrdering
    {
        $ordering = self::getContainer()->get(LabelOrdering::class);
        self::assertInstanceOf(LabelOrdering::class, $ordering);

        return $ordering;
    }

    private function labels(): LabelRepository
    {
        $labels = self::getContainer()->get(LabelRepository::class);
        self::assertInstanceOf(LabelRepository::class, $labels);

        return $labels;
    }
}
