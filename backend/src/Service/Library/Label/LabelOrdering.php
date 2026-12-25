<?php

declare(strict_types=1);

namespace App\Service\Library\Label;

use App\Entity\Label;
use App\Entity\User;
use App\Enum\LabelCollection;
use App\Repository\LabelRepository;
use App\Service\Foundation\Ordering\ExactSetGuard;
use App\Service\Library\Label\Model\RestoredLabelModel;
use Doctrine\ORM\EntityManagerInterface;

final readonly class LabelOrdering
{
    private const string ALL_LABELS_MESSAGE = 'labelIds must list exactly all of your labels.';

    public function __construct(
        private LabelRepository $labels,
        private ExactSetGuard $exactSet,
        private LabelEditor $editor,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @param list<int> $orderedLabelIds */
    public function reorder(User $user, LabelCollection $collection, array $orderedLabelIds): void
    {
        $byId = $this->collectOwnedLabelsById($user);
        $this->exactSet->assertPermutation($orderedLabelIds, array_keys($byId), self::ALL_LABELS_MESSAGE);
        self::numberCollection($collection, array_map(
            static fn (int $labelId): Label => $byId[$labelId],
            $orderedLabelIds,
        ));
        $this->entityManager->flush();
    }

    /**
     * A restore's order, per collection: the listed labels by their place there, then the rest alphabetically.
     * A missing name is created; one listed twice, in any case, counts as first listed in Labels.
     *
     * @param list<RestoredLabelModel> $restoredLabels
     */
    public function orderRestored(User $user, array $restoredLabels): void
    {
        $listed = $this->applyRestoredLabels($user, $restoredLabels);
        $unlisted = self::sortAlphabetically(array_diff_key($this->collectOwnedLabelsById($user), $listed));
        foreach (LabelCollection::cases() as $collection) {
            self::numberCollection($collection, self::sortByPositionIn($collection, $listed) + $unlisted);
        }
        $this->entityManager->flush();
    }

    /**
     * @param list<RestoredLabelModel> $restoredLabels
     *
     * @return array<int, Label> in the order of Labels, each at the positions restored for it
     */
    private function applyRestoredLabels(User $user, array $restoredLabels): array
    {
        usort(
            $restoredLabels,
            static fn (RestoredLabelModel $left, RestoredLabelModel $right): int
                => $left->positions->labeled <=> $right->positions->labeled,
        );
        $listed = [];
        foreach ($restoredLabels as $restored) {
            $label = $this->editor->ensureNamed($user, $restored->name);
            if (!isset($listed[$label->requireId()])) {
                $label->restyle($restored->style);
                $label->moveTo($restored->positions);
                $listed[$label->requireId()] = $label;
            }
        }

        return $listed;
    }

    /**
     * @param array<int, Label> $byId
     *
     * @return array<int, Label>
     */
    private static function sortByPositionIn(LabelCollection $collection, array $byId): array
    {
        $place = static fn (Label $label): int => $label->getPositions()->getPositionIn($collection);
        uasort($byId, static fn (Label $left, Label $right): int => $place($left) <=> $place($right));

        return $byId;
    }

    /** @param array<int, Label> $ordered */
    private static function numberCollection(LabelCollection $collection, array $ordered): void
    {
        foreach (array_values($ordered) as $index => $label) {
            $label->moveTo($label->getPositions()->withPositionIn($collection, $index));
        }
    }

    /**
     * @param array<int, Label> $byId
     *
     * @return array<int, Label>
     */
    private static function sortAlphabetically(array $byId): array
    {
        $sortKey = static fn (Label $label): array => [mb_strtolower($label->getName()), $label->requireId()];
        uasort($byId, static fn (Label $left, Label $right): int => $sortKey($left) <=> $sortKey($right));

        return $byId;
    }

    /** @return array<int, Label> */
    private function collectOwnedLabelsById(User $user): array
    {
        $byId = [];
        foreach ($this->labels->findForUser($user->requireId()) as $label) {
            $byId[$label->requireId()] = $label;
        }

        return $byId;
    }
}
