<?php

declare(strict_types=1);

namespace App\Service\Library\Label;

use App\Entity\Label;
use App\Entity\User;
use App\Repository\LabelRepository;
use App\Service\Foundation\Ordering\ExactSetGuard;
use App\Service\Foundation\Ordering\PositionReorderer;

final readonly class LabelOrdering
{
    private const string ALL_LABELS_MESSAGE = 'labelIds must list exactly all of your labels.';

    public function __construct(
        private LabelRepository $labels,
        private ExactSetGuard $exactSet,
        private PositionReorderer $reorderer,
    ) {
    }

    /** @param list<int> $orderedLabelIds */
    public function reorder(User $user, array $orderedLabelIds): void
    {
        $byId = $this->ownedLabelsById($user);
        $this->exactSet->assertPermutation($orderedLabelIds, array_keys($byId), self::ALL_LABELS_MESSAGE);
        $this->reorderer->reorder($orderedLabelIds, $byId);
    }

    /** @return array<int, Label> */
    private function ownedLabelsById(User $user): array
    {
        $byId = [];
        foreach ($this->labels->findForUser($user->requireId()) as $label) {
            $byId[$label->requireId()] = $label;
        }

        return $byId;
    }
}
