<?php

declare(strict_types=1);

namespace App\Service\Library\Label\Model;

use App\Entity\LabelPositions;
use App\Entity\LabelStyle;

final readonly class RestoredLabelModel
{
    public function __construct(
        public string $name,
        public LabelStyle $style,
        public LabelPositions $positions,
    ) {
    }
}
