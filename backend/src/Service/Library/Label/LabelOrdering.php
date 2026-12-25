<?php

declare(strict_types=1);

namespace App\Service\Library\Label;

use App\Entity\Label;
use App\Entity\LabelPositions;
use App\Entity\User;
use App\Enum\LabelCollection;
use App\Repository\LabelRepository;
use App\Service\Foundation\Ordering\ExactSetGuard;
use App\Service\Library\Label\Model\LabelChangeModel;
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
        foreach ($orderedLabelIds as $index => $labelId) {
            $label = $byId[$labelId];
            $label->moveTo($label->getPositions()->withPositionIn($collection, $index));
        }
        $this->entityManager->flush();
    }

    /**
     * A restore's order: the listed names first, a name the account lacks created, then every other label
     * alphabetically. A name listed twice, in any case, keeps its first place and its first style.
     *
     * @param list<LabelChangeModel> $restoredInOrder
     */
    public function orderRestored(User $user, array $restoredInOrder): void
    {
        $listed = [];
        foreach ($restoredInOrder as $restored) {
            $label = $this->editor->ensureNamed($user, $restored->name);
            if (!isset($listed[$label->requireId()])) {
                $label->restyle($restored->style);
                $listed[$label->requireId()] = $label;
            }
        }

        $byId = $listed + self::sortAlphabetically($this->collectOwnedLabelsById($user));
        foreach (array_values($byId) as $index => $label) {
            $label->moveTo(LabelPositions::fromSharedPosition($index));
        }
        $this->entityManager->flush();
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
