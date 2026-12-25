<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Label;
use App\Entity\LabelPositions;
use App\Entity\User;

/** A stored label at the same given position in every collection. For a DbTestCase. */
trait PersistsLabels
{
    private function persistLabel(User $user, string $name, int $position): Label
    {
        $label = new Label($user, $name);
        $label->moveTo(LabelPositions::fromSharedPosition($position));
        $this->entityManager->persist($label);
        $this->entityManager->flush();

        return $label;
    }
}
