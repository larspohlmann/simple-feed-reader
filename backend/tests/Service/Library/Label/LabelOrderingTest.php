<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label;

use App\Entity\Label;
use App\Entity\User;
use App\Exception\InvalidSelectionException;
use App\Repository\LabelRepository;
use App\Service\Library\Label\LabelOrdering;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;

final class LabelOrderingTest extends DbTestCase
{
    use SeedsUsers;

    private const string SET_MESSAGE = 'labelIds must list exactly all of your labels.';

    public function testReorderSetsEachPositionToItsIndex(): void
    {
        $user = $this->user('label-orderer@example.com');
        $seeded = $this->labels()->findForUser($user->requireId())[0];
        $first = $this->label($user, 'A', 1);
        $second = $this->label($user, 'B', 2);
        $third = $this->label($user, 'C', 3);

        $this->ordering()->reorder(
            $user,
            [$third->requireId(), $first->requireId(), $second->requireId(), $seeded->requireId()],
        );

        $this->entityManager->clear();
        $reloaded = $this->labels()->findForUser($user->requireId());
        self::assertSame(
            ['C', 'A', 'B', 'Read later'],
            array_map(static fn (Label $label): string => $label->getName(), $reloaded),
        );
        self::assertSame([0, 1, 2, 3], array_map(static fn (Label $label): int => $label->getPosition(), $reloaded));
    }

    public function testReorderRefusesAMissingLabel(): void
    {
        $user = $this->user('label-missing@example.com');
        $first = $this->label($user, 'A', 0);
        $this->label($user, 'B', 1);

        $this->expectException(InvalidSelectionException::class);
        $this->expectExceptionMessage(self::SET_MESSAGE);
        $this->ordering()->reorder($user, [$first->requireId()]);
    }

    public function testReorderRefusesAnotherUsersLabel(): void
    {
        $user = $this->user('label-owner-orderer@example.com');
        $own = $this->label($user, 'A', 0);
        $stranger = $this->label($this->user('label-stranger-orderer@example.com'), 'B', 0);

        $this->expectException(InvalidSelectionException::class);
        $this->expectExceptionMessage(self::SET_MESSAGE);
        $this->ordering()->reorder($user, [$own->requireId(), $stranger->requireId()]);
    }

    public function testReorderRefusesARepeatedId(): void
    {
        $user = $this->user('label-repeat@example.com');
        $first = $this->label($user, 'A', 0);
        $this->label($user, 'B', 1);

        $this->expectException(InvalidSelectionException::class);
        $this->expectExceptionMessage(self::SET_MESSAGE);
        $this->ordering()->reorder($user, [$first->requireId(), $first->requireId()]);
    }

    private function label(User $user, string $name, int $position): Label
    {
        $label = new Label($user, $name);
        $label->setPosition($position);
        $this->entityManager->persist($label);
        $this->entityManager->flush();

        return $label;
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
